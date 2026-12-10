<?php
/**
 * pages/ の解決と明示ルートの安全性。smoke.sh から呼ばれ、"ok <desc>" / "FAIL <desc>" を 1 行ずつ出す。
 *
 * - GET /x.post が pages/x.post.php（POST 専用）に当たると、CSRF の確認（書き込み系のメソッドだけ）を素通りする
 * - 明示ルートの `.` は文字どおり（/sitemap.xml が /sitemapXxml に当たらない）
 */
require __DIR__ . '/../vendor/autoload.php';

use Washi\{App, Request};

$fail = 0;
$check = function (string $desc, bool $cond) use (&$fail) {
    if ($cond) { echo "ok $desc\n"; } else { echo "FAIL $desc\n"; $fail++; }
};

$root = sys_get_temp_dir() . '/washi-resolve-' . getmypid();
@mkdir("$root/pages/items", 0777, true);
file_put_contents("$root/pages/items/save.post.php", '<?php return fn() => "saved";');
file_put_contents("$root/pages/items/edit.php", '<?php return fn(int $id) => "edit $id";');
putenv('LOG_TARGET=stderr');

$app = new App($root);
$app->get('/sitemap.xml', fn() => 'map');
$status = fn(string $method, string $uri) => $app->handle(Request::create($method, $uri))->getStatus();

$check('POST /items/save → save.post.php',        $status('POST', '/items/save') === 200);
$check('GET /items/save.post → 404 (no csrf bypass)', $status('GET', '/items/save.post') === 404);
$check('GET /items/save.POST → 404',              $status('GET', '/items/save.POST') === 404);
$check('GET /items/save.post/1 → 404',            $status('GET', '/items/save.post/1') === 404);
$check('GET /items/edit/3 still works',           $status('GET', '/items/edit/3') === 200);
$check('route: /sitemap.xml matches',             $status('GET', '/sitemap.xml') === 200);
$check('route: dot is literal (/sitemapXxml 404)', $status('GET', '/sitemapXxml') === 404);

array_map('unlink', glob("$root/pages/items/*"));
@rmdir("$root/pages/items"); @rmdir("$root/pages"); @rmdir($root);
exit($fail ? 1 : 0);
