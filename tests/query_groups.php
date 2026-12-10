<?php
/**
 * where(fn) のグループ条件の検証。smoke.sh から呼ばれ、1 行 1 件で "ok <desc>" / "FAIL <desc>" を出す。
 *
 * ここだけ HTTP を使わず Query を直接叩く。検証したいのは SQL 文字列とプレースホルダ名で、
 * example アプリ越しでは観測しにくいため。
 */
require __DIR__ . '/../vendor/autoload.php';

use Washi\Db\{Db, Connection, Query};

$db = tempnam(sys_get_temp_dir(), 'washi_q') . '.db';
register_shutdown_function(fn() => @unlink($db));
Db::addConnection('default', Connection::sqlite($db));
Db::execute('CREATE TABLE t (id INTEGER PRIMARY KEY, grp TEXT, pub INTEGER)');
foreach ([[1, 'a', 1], [2, 'b', 1], [3, 'c', 0]] as [$id, $g, $p]) {
    Db::table('t')->insert(['id' => $id, 'grp' => $g, 'pub' => $p]);
}

$sqlOf = function (Query $q): string {
    $m = (new ReflectionObject($q))->getMethod('buildSelect');
    $m->setAccessible(true);
    return $m->invoke($q);
};

$fail = 0;
$check = function (string $desc, bool $cond) use (&$fail) {
    if ($cond) { echo "ok $desc\n"; } else { echo "FAIL $desc\n"; $fail++; }
};

// 外側の where と、グループ内の where でプレースホルダ名が衝突していた（:w0 が上書きされ 0 件になる）
$q = Db::table('t')->where('pub', 1)->where(fn($s) => $s->where('grp', 'a')->orWhere('grp', 'b'));
$check('group: outer placeholder not clobbered', $q->count() === 2);
$check('group: no duplicate :w0 binding', substr_count($sqlOf($q), ':w0') === 1);

// 順序を入れ替えても同じ
$check('group first, then outer where', Db::table('t')->where(fn($s) => $s->where('grp', 'a')->orWhere('grp', 'b'))->where('pub', 1)->count() === 2);

// 入れ子のグループは 'sql' キーを持たないため、以前は SQL に落ちず壊れた SQL になっていた
$nested = Db::table('t')->where('pub', 1)->where(fn($s) => $s->where('grp', 'a')->orWhere(fn($t) => $t->where('grp', 'b')->where('pub', 1)));
$check('nested group compiles', str_contains($sqlOf($nested), '(grp = :w1 OR (grp = :w2 AND pub = :w3))'));
$check('nested group result', $nested->count() === 2);

// 他の where 系と混在しても名前が衝突しない
$mixed = Db::table('t')->whereIn('grp', ['a', 'b'])->whereBetween('id', 1, 3)->whereLike('grp', '%a%')
    ->where(fn($s) => $s->where('pub', 1))->whereRaw('(id > ? OR id < ?)', [0, 99]);
$check('mixed where-types keep unique names', $mixed->count() === 1);

// 空のグループは WHERE を汚さない
$check('empty group ignored', !str_contains($sqlOf(Db::table('t')->where('pub', 1)->where(fn($s) => null)), '()'));

// orderBy は列名を常にクォートする（?sort= をそのまま渡しても SQL にならない）。式は orderByRaw()
$ids = fn(Query $q) => array_map(fn($r) => (int)$r->id, $q->asRaw()->all()->toArray());
$check('orderBy: col + dir',             $ids(Db::table('t')->orderBy('id', 'desc')) === [3, 2, 1]);
$check('orderBy: "col DESC" still works', $ids(Db::table('t')->orderBy('t.id DESC')) === [3, 2, 1]);
$check('orderBy: "col DESC" quoted',      str_contains($sqlOf(Db::table('t')->orderBy('id DESC')), 'ORDER BY "id" DESC'));
$threw = function (string $col): bool {
    try { Db::table('t')->orderBy($col); return false; } catch (InvalidArgumentException) { return true; }
};
$check('orderBy: subquery rejected',      $threw('(SELECT 1) DESC'));
$check('orderBy: function rejected',      $threw('RANDOM()'));
$check('orderBy: tab-joined expr rejected', $threw("id\tDESC,\t(SELECT 1)"));
$check('orderBy: odd name stays quoted',  str_contains($sqlOf(Db::table('t')->orderBy('id";--')), 'ORDER BY "id"";--" ASC'));
$check('orderByRaw: passes through',      count($ids(Db::table('t')->orderByRaw('RANDOM()'))) === 3);

// where() の演算子は SQL にそのまま入るので、知っているものだけ通す
$opThrew = function (string $op): bool {
    try { Db::table('t')->where('id', $op, 1); return false; } catch (InvalidArgumentException) { return true; }
};
$check('where: injected operator rejected', $opThrew('= 1 OR 1=1 --'));
$check('where: known operators pass',       !$opThrew('>=') && !$opThrew('not like') && !$opThrew('<>'));
$check('where: IN / NOT IN with array',      str_contains($sqlOf(Db::table('t')->where('id', 'in', [1, 2])), 'id IN (')
    && str_contains($sqlOf(Db::table('t')->where('id', 'NOT IN', [1, 2])), 'id NOT IN ('));
$check('where: IS NOT null → IS NOT NULL',  str_contains($sqlOf(Db::table('t')->where('pub', 'IS NOT', null)), 'pub IS NOT NULL'));

// 書き込みの列名は常にクォート（入力のキーが SQL にならない）。プレースホルダは連番（a-b と a_b が衝突しない）
$evil = "grp = 'x', pub";
$wrote = function (callable $fn): bool { try { $fn(); return true; } catch (PDOException) { return false; } };
$check('update: key with SQL is not injected', !$wrote(fn() => Db::table('t')->where('id', 1)->update([$evil => 9]))
    && Db::table('t')->where('id', 1)->getValue('grp') === 'a');
$check('insert: key with SQL is not injected', !$wrote(fn() => Db::table('t')->insert(['id' => 9, $evil => 1])));
Db::execute('CREATE TABLE u ("a-b" TEXT, a_b TEXT)');
Db::table('u')->insert(['a-b' => 'dash', 'a_b' => 'under']);
$row = Db::table('u')->asRaw()->first();
$check('insert: similar keys keep own values', $row->{'a-b'} === 'dash' && $row->a_b === 'under');
Db::table('u')->update(['a-b' => 'd2', 'a_b' => 'u2']);
$row = Db::table('u')->asRaw()->first();
$check('update: similar keys keep own values', $row->{'a-b'} === 'd2' && $row->a_b === 'u2');

// マイグレーションはファイル単位で適用する。途中の文で失敗したら前半も残さず、直したファイルをそのまま流し直せる
$mdir = sys_get_temp_dir() . '/washi-mig-' . getmypid();
@mkdir($mdir);
file_put_contents("$mdir/001_half.sql", "CREATE TABLE half_a (id INTEGER);\nINSERT INTO no_such_table VALUES (1);");
$failed = false;
try { Db::migrate($mdir); } catch (RuntimeException) { $failed = true; }
$exists = fn(string $t) => (bool)Db::table('sqlite_master')->where('name', $t)->asRaw()->first();
$check('migrate: failure leaves no half table', $failed && !$exists('half_a'));
file_put_contents("$mdir/001_half.sql", "CREATE TABLE half_a (id INTEGER);\nCREATE TABLE half_b (id INTEGER PRIMARY KEY);");
$check('migrate: fixed file runs again', Db::migrate($mdir) === ['001_half.sql'] && $exists('half_a') && $exists('half_b'));
array_map('unlink', glob("$mdir/*")); @rmdir($mdir);

exit($fail === 0 ? 0 : 1);
