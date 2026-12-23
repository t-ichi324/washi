<?php
/** GET /_health（Health）と Log::parse。smoke.sh から呼ばれ、"ok <desc>" / "FAIL <desc>" を 1 行ずつ出す。 */
require __DIR__ . '/../vendor/autoload.php';

use Washi\App;
use Washi\Health;
use Washi\Log;
use Washi\Request;
use Washi\Db\Db;

$fail = 0;
$check = function (string $desc, bool $cond) use (&$fail) {
    if ($cond) { echo "ok $desc\n"; } else { echo "FAIL $desc\n"; $fail++; }
};

$root = sys_get_temp_dir() . '/washi-health-' . bin2hex(random_bytes(4));
mkdir("$root/storage", 0777, true);
$token = str_repeat('a1', 16);

$make = function (array $config = []) use ($root, $token): App {
    $app = new App($root, $config + ['log' => "$root/log", 'ip_allowlist' => 'none.txt', 'health_token' => $token]);
    $app->get('/', fn() => 'top');
    return $app;
};
$call = fn(App $app, array $server = [], string $method = 'GET', string $path = '/_health')
    => $app->handle(Request::create($method, $path, [], [], $server + ['REMOTE_ADDR' => '192.0.2.10']));
$auth = ['HTTP_X_HEALTH_TOKEN' => $token];
$json = fn($res) => json_decode($res->getBody(), true);

// ── Log::write と Log::parse の往復（書式を変えたらここが落ちる） ──
$app = $make();
Log::warning('HTTP 403: Forbidden', ['path' => '/admin']);
Log::error("複数行の\nメッセージ");
$lines = file("$root/log/" . date('Y-m-d') . '.log', FILE_IGNORE_NEW_LINES);
$p = Log::parse($lines[0]);
$check('parse: write → parse',           $p !== null && $p['level'] === 'warning' && $p['message'] === 'HTTP 403: Forbidden' && $p['context'] === '{"path":"/admin"}');
$check('parse: newline kept on one line', count($lines) === 2 && Log::parse($lines[1])['message'] === '複数行の\nメッセージ');
$check('parse: no context',              Log::parse('[2026-01-02 03:04:05] INFO: hello')['context'] === null);
$check('parse: other format → null',     Log::parse('PHP Fatal error: x') === null && Log::parse('[2026/01/02] ERROR: x') === null);
unlink("$root/log/" . date('Y-m-d') . '.log');

// ── 有効化と認証 ──
$check('off without token',              $call($make(['health_token' => '']), $auth)->getStatus() === 404);
$check('off with short token',           $call($make(['health_token' => 'short']), ['HTTP_X_HEALTH_TOKEN' => 'short'])->getStatus() === 404);
$check('wrong token → 404',              $call($app, ['HTTP_X_HEALTH_TOKEN' => 'x' . substr($token, 1)])->getStatus() === 404);
$check('no token → 404',                 $call($app)->getStatus() === 404);
$check('POST → 404',                     $call($app, $auth, 'POST')->getStatus() === 404);
$res = $call($app, $auth);
$check('token → 200 JSON',               $res->getStatus() === 200 && str_starts_with((string)$res->getHeader('Content-Type'), 'application/json'));
$check('no-store',                       $res->getHeader('Cache-Control') === 'no-store');
$r = $json($res);
$check('shape v1',                       $r['v'] === 1 && $r['status'] === 'ok' && $r['checks'] === [] && $res->getBody() !== '' && str_contains($res->getBody(), '"checks":{}'));
$check('other pages untouched',          $call($app, [], 'GET', '/')->getBody() === 'top');
$check('ip: listed passes',              $call($make(['health_ips' => '192.0.2.0/24, 198.51.100.1']), $auth)->getStatus() === 200);
$check('ip: other → 404',                $call($make(['health_ips' => '198.51.100.1']), $auth)->getStatus() === 404);
$check('query token ignored',          $call($app, [], 'GET', "/_health?token=$token")->getStatus() === 404);

// ── ログの集計 ──
$today = date('Y-m-d');
$yest = date('Y-m-d', strtotime('-1 day'));
$now = date('Y-m-d H:i:s');
$old = date('Y-m-d H:i:s', time() - 30 * 3600);
file_put_contents("$root/log/$yest.log", implode("\n", [
    "[$old] ERROR: 期間外のエラー",
    "期間外の読めない行",
]) . "\n");
file_put_contents("$root/log/$today.log", implode("\n", [
    "[$now] WARNING: HTTP 403: Forbidden {\"path\":\"/a\"}",
    "[$now] WARNING: HTTP 403: Forbidden {\"path\":\"/b\"}",
    "[$now] ERROR: 送信失敗 taro@example.com 09012345678",
    "[$now] ERROR: 送信失敗 hanako@example.jp 0312345678",
    "[$now] INFO: 数えない",
]) . "\n");
$r = $json($call($make(), $auth));
$log = $r['log'];
$check('log: counts in window',          $log['error'] === 2 && $log['warning'] === 2 && $log['unparsed'] === 0);
$check('log: error → status error',      $r['status'] === 'error');
$check('log: grouped + masked',          $log['top'][0]['level'] === 'error' && $log['top'][0]['count'] === 2 && $log['top'][0]['message'] === '送信失敗 <email> #');
$check('log: no ctx, no personal data',  !str_contains(json_encode($r, JSON_UNESCAPED_UNICODE), 'taro') && !str_contains(json_encode($r), '/a"'));
$check('log: 403 kept, fp stable',       $log['top'][1]['message'] === 'HTTP 403: Forbidden' && strlen($log['top'][1]['fp']) === 12
                                         && $log['top'][1]['fp'] === $json($call($make(), $auth))['log']['top'][1]['fp']);
$sinceOld = date('Y-m-d H:i:s', time() - 31 * 3600);
$check('since: datetime',                $json($call($make(), $auth, 'GET', '/_health?since=' . rawurlencode($sinceOld)))['log']['error'] === 3);
$check('since: unix time + echo',        ($r2 = $json($call($make(), $auth, 'GET', '/_health?since=' . (time() - 60))))['log']['error'] === 2
                                         && abs(strtotime($r2['since']) - (time() - 60)) <= 2);
$check('since: exclusive (= since out)', $json($call($make(), $auth, 'GET', '/_health?since=' . rawurlencode($now)))['log']['error'] === 0);
$check('since: capped at 7 days',        abs(strtotime($json($call($make(), $auth, 'GET', '/_health?since=2000-01-01'))['since']) - (time() - 168 * 3600)) <= 2);
$check('since: unreadable → 24 hours',   $json($call($make(), $auth, 'GET', '/_health?since=xyz'))['log']['error'] === 2);

file_put_contents("$root/log/$today.log", "[$now] WARNING: HTTP 404: Not Found\n");
$r = $json($call($make(), $auth));
$check('log: warnings alone stay ok',    $r['log']['warning'] === 1 && $r['status'] === 'ok');
file_put_contents("$root/log/$today.log", "書式の違う行\n", FILE_APPEND);
$r = $json($call($make(), $auth));
$check('log: unparsed → warn',           $r['log']['unparsed'] === 1 && $r['status'] === 'warn');
unlink("$root/log/$today.log");
unlink("$root/log/$yest.log");
$check('log: stderr → null',             $json($call($make(['log' => 'stderr']), $auth))['log'] === null);
$r = $json($call($make(), $auth));
$check('log: writable, tz',              $r['log']['writable'] === true && $r['tz'] === date('P') && $r['status'] === 'ok');
chmod("$root/log", 0555);
$r = $json($call($make(), $auth));
chmod("$root/log", 0777);
$check('log: not writable → error',      $r['log']['writable'] === false && $r['status'] === 'error');
$check('log: dir not yet made → ok',     $json($call($make(['log' => "$root/log/new/sub"]), $auth))['log']['writable'] === true);

// ── DB ──
$dbFile = "$root/storage/app.db";
$check('db: unused SQLite → none',       $json($call($make(), $auth))['db']['status'] === 'none' && !is_file($dbFile));
Db::pdo()->exec('CREATE TABLE t (id INTEGER)');
$check('db: ok',                         $json($call($make(), $auth))['db']['status'] === 'ok');

// ── メンテナンス中も答える ──
file_put_contents("$root/storage/maintenance", '');
$res = $call($make(), $auth);
$check('maintenance: still answers',     $res->getStatus() === 200 && $json($res)['maintenance'] === true && $json($res)['status'] === 'warn');
$check('maintenance: pages still 503',   $call($make(), [], 'GET', '/')->getStatus() === 503);
unlink("$root/storage/maintenance");

// ── アプリ固有の確認 ──
Health::check('backup', fn() => ['status' => 'warn', 'hours' => 50]);
$r = $json($call($make(), $auth));
$check('check: array kept',              $r['checks']['backup'] === ['status' => 'warn', 'hours' => 50] && $r['status'] === 'warn');
Health::check('mail', fn() => false);
Health::check('boom', fn() => throw new RuntimeException('壊れた'));
Health::check('odd', fn() => ['status' => 'bad']);
$r = $json($call($make(), $auth));
$check('check: false → error',           $r['checks']['mail']['status'] === 'error' && $r['status'] === 'error');
$check('check: exception → error',       $r['checks']['boom'] === ['status' => 'error', 'message' => 'RuntimeException: 壊れた']);
$check('check: unknown status → error',  $r['checks']['odd']['status'] === 'error');
Health::clearChecks();
$check('check: cleared',                 $json($call($make(), $auth))['checks'] === []);

// ── GET /_health/logs（ファイル一覧と中身。名前の付け方・書式は見ない） ──
$logs = fn(App $app, string $q = '', array $h = []) => $call($app, $h + $auth, 'GET', '/_health/logs' . ($q === '' ? '' : "?$q"));
$on = $make(['health_logs' => true]);
array_map('unlink', glob("$root/log/*") ?: []);
file_put_contents("$root/log/access-2026-12.log", "a1\na2\npart");
file_put_contents("$root/log/.hidden", 'x');
@mkdir("$root/log/sub");
@symlink("$root/storage", "$root/log/link");
file_put_contents("$root/secret.txt", 'secret');
$check('logs: off by default',           $logs($make())->getStatus() === 404);
$check('logs: needs token',              $call($on, [], 'GET', '/_health/logs')->getStatus() === 404);
$res = $logs($on);
$names = array_column($json($res)['files'] ?? [], 'name');
$check('logs: list',                     $res->getStatus() === 200 && in_array('access-2026-12.log', $names, true) && $res->getHeader('Cache-Control') === 'no-store');
$check('logs: list skips dot/dir/link',  !array_intersect(['.hidden', 'sub', 'link', '.', '..'], $names));
$res = $logs($on, 'file=access-2026-12.log');
$check('logs: whole lines only',         $res->getStatus() === 200 && $res->getBody() === "a1\na2\n" && $res->getHeader('X-Log-Next') === '6' && $res->getHeader('X-Log-Size') === '10');
$check('logs: offset continues',         $logs($on, 'file=access-2026-12.log&offset=3')->getBody() === "a2\n");
file_put_contents("$root/log/access-2026-12.log", "ial\n", FILE_APPEND);
$res = $logs($on, 'file=access-2026-12.log&offset=6');
$check('logs: finished line later',      $res->getBody() === "partial\n" && $res->getHeader('X-Log-Next') === '14');
$check('logs: offset past end clamped',  $logs($on, 'file=access-2026-12.log&offset=999')->getHeader('X-Log-Next') === '14');
file_put_contents("$root/log/big.log", str_repeat('x', Health::LOG_CHUNK + 10));
$check('logs: long line cut at limit',   strlen($logs($on, 'file=big.log')->getBody()) === Health::LOG_CHUNK);
foreach (['../secret.txt', '.hidden', 'link', 'sub', 'none.log', 'a/b.log'] as $bad) {
    $check("logs: refuse $bad",          $logs($on, 'file=' . rawurlencode($bad))->getStatus() === 404);
}
$check('logs: bad offset → 404',         $logs($on, 'file=big.log&offset=-1')->getStatus() === 404);
$check('logs: health still works',       $call($on, $auth)->getStatus() === 200);
@unlink("$root/log/link"); @rmdir("$root/log/sub"); @unlink("$root/secret.txt"); @unlink("$root/log/.hidden");

array_map('unlink', glob("$root/{storage,log}/*", GLOB_BRACE) ?: []);
exit($fail ? 1 : 0);
