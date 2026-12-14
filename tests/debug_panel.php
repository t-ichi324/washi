<?php
/**
 * デバッグパネルの注入条件。smoke.sh から呼ばれ、"ok <desc>" / "FAIL <desc>" を 1 行ずつ出す。
 *
 * パネルは「ページ遷移」かつ「完全な HTML 文書（</body> あり）」にだけ入る。部分ロード用の断片に入れると、
 * 差し込んだ先で #washi-debug が二重になる（Sec-Fetch-Mode は http://*.test などでは送られないので構造でも判定する）。
 */
require __DIR__ . '/../vendor/autoload.php';

use Washi\App;
use Washi\Request;

$fail = 0;
$check = function (string $desc, bool $cond) use (&$fail) {
    if ($cond) { echo "ok $desc\n"; } else { echo "FAIL $desc\n"; $fail++; }
};

$root = sys_get_temp_dir() . '/washi-dbg-' . getmypid();
@mkdir($root);
$app = new App($root, ['debug' => true, 'log' => 'stderr']);
$app->get('/doc/{id}', fn() => '<html><body><script>var s = "</body>";</script>doc</body></html>');
$app->get('/frag', fn() => '<li>item</li>');

$body = $app->handle(Request::create('GET', '/doc/5'))->getBody();
$check('panel: full document → injected',   str_contains($body, 'id="washi-debug"'));
$check('panel: explicit route shown',       str_contains($body, 'route GET|HEAD /doc/{id}'));
$check('panel: only before last </body>',   substr_count($body, 'id="washi-debug"') === 1 && str_ends_with($body, '</details></body></html>'));
$check('panel: fragment → not injected',    $app->handle(Request::create('GET', '/frag'))->getBody() === '<li>item</li>');
$check('panel: fetch() → not injected',     !str_contains($app->handle(Request::create('GET', '/doc/5', server: ['HTTP_SEC_FETCH_MODE' => 'cors']))->getBody(), 'washi-debug'));

$app->get('/boom', function () { throw new \RuntimeException('<boom>', 0, new \LogicException('root-cause')); });
$app->get('/soft404', fn() => \Washi\Response::html('<html><body>none</body></html>', 404));
$panelOf = fn(string $path) => strstr($app->handle(Request::create('GET', $path))->getBody(), '<details id="washi-debug"') ?: '';

$p = $panelOf('/boom');
$check('panel: 500 → Error tab selected',   str_contains($p, 'id="wd-error" checked') && str_contains($p, 'Error (1)'));
$check('panel: 500 → red with mark',        str_contains($p, 'class="wd-e5"') && str_contains($p, '<summary>🔴 '));
$check('panel: message escaped, cause shown', str_contains($p, 'RuntimeException: &lt;boom&gt;') && str_contains($p, 'root-cause'));
$p = $panelOf('/nothing');
$check('panel: 404 → amber with Error tab', str_contains($p, 'class="wd-e4"') && str_contains($p, '<summary>⚠️ ') && str_contains($p, 'Error (1)'));
$p = $panelOf('/soft404');
$check('panel: 404 without exception → amber, no Error tab', str_contains($p, 'class="wd-e4"') && !str_contains($p, 'wd-error'));
$p = $panelOf('/doc/5');
$check('panel: 200 → no mark, errors cleared', str_contains($p, '<summary>washi · ') && !str_contains($p, 'wd-error') && !str_contains($p, 'class="wd-e'));

// コードの表示位置: FW のコードは出さず、アプリ側の呼び出し行を出す
$hit = fn(string $html) => preg_match('/class="hit"><span class="ln">\d+<\/span>([^<]*)/', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null;
$app->get('/abort', function () { abort(404, 'gone'); });
$app->get('/abort500', function () { abort(500); });
$app->get('/find', fn() => Doc::findOrFail(1));
class Doc extends \Washi\Db\Entity {}
\Washi\Db\Db::connection()->getPdo()->exec('CREATE TABLE doc (id INTEGER PRIMARY KEY)');

$body = $app->handle(Request::create('GET', '/nothing'))->getBody();
$check('panel: unknown URL → no code, path shown', $hit($body) === null && substr_count($body, "GET /nothing\nthrown at ") === 2);
$body = $app->handle(Request::create('GET', '/abort'))->getBody();
$check('panel: abort() → caller line',        str_contains((string)$hit($body), "abort(404, 'gone')") && str_contains((string)$hit($panelOf('/abort')), "abort(404, 'gone')"));
$check('panel: abort(500) → caller line',     str_contains((string)$hit($panelOf('/abort500')), 'abort(500)'));
$check('panel: findOrFail → caller line',     str_contains((string)$hit($panelOf('/find')), 'Doc::findOrFail(1)'));
$check('panel: app exception → thrown line',  str_contains((string)$hit($panelOf('/boom')), 'new \\RuntimeException'));
$app->use(function (Request $r, \Closure $next) { return $next($r); });
$check('panel: 404 through $next() → no code', $hit($panelOf('/nothing')) === null);

foreach (glob("$root/storage/*") ?: [] as $f) if (is_file($f)) @unlink($f);
@rmdir("$root/storage");
@rmdir($root);
exit($fail ? 1 : 0);
