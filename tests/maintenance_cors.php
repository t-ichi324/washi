<?php
/** メンテナンスモードと CORS。smoke.sh から呼ばれ、"ok <desc>" / "FAIL <desc>" を 1 行ずつ出す。 */
require __DIR__ . '/../vendor/autoload.php';

use Washi\App;
use Washi\Request;

$fail = 0;
$check = function (string $desc, bool $cond) use (&$fail) {
    if ($cond) { echo "ok $desc\n"; } else { echo "FAIL $desc\n"; $fail++; }
};

$root = sys_get_temp_dir() . '/washi-mc-' . bin2hex(random_bytes(4));
mkdir("$root/storage", 0777, true);
file_put_contents("$root/allow.txt", "192.0.2.10\n");

$make = function (array $config = []) use ($root): App {
    $app = new App($root, $config + ['log' => "$root/log", 'ip_allowlist' => 'none.txt']);
    $app->get('/', fn() => 'top');
    $app->get('/api/items', fn() => ['a' => 1]);
    $app->post('/api/items', fn() => abort(422, 'bad'));
    $app->get('/apix', fn() => 'x');
    return $app;
};
$call = fn(App $app, string $method, string $path, array $server = []) => $app->handle(Request::create($method, $path, [], [], $server));

// ── CORS ──
$origin = ['HTTP_ORIGIN' => 'https://front.example'];
$pre = $origin + ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type'];
$allow = fn($res) => $res->getHeader('Access-Control-Allow-Origin');

$off = $make();
$check('cors: off by default',              $allow($call($off, 'GET', '/api/items', $origin)) === null);
$check('cors: off → preflight not answered', $call($off, 'OPTIONS', '/api/items', $pre)->getStatus() !== 204);

$app = $make(['cors_origins' => 'https://front.example/, https://other.example']);
$check('cors: listed origin allowed',       $allow($call($app, 'GET', '/api/items', $origin)) === 'https://front.example');
$check('cors: Vary: Origin',                $call($app, 'GET', '/api/items', $origin)->getHeader('Vary') === 'Origin');
$check('cors: unlisted origin',             $allow($call($app, 'GET', '/api/items', ['HTTP_ORIGIN' => 'https://evil.example'])) === null);
$check('cors: outside /api',                $allow($call($app, 'GET', '/', $origin)) === null && $allow($call($app, 'GET', '/apix', $origin)) === null);
$res = $call($app, 'OPTIONS', '/api/items', $pre);
$check('cors: preflight 204',               $res->getStatus() === 204 && $res->getHeader('Access-Control-Allow-Headers') === 'content-type'
                                            && str_contains((string)$res->getHeader('Access-Control-Allow-Methods'), 'POST'));
$check('cors: error response readable',     $allow($call($app, 'POST', '/api/items', $origin)) === 'https://front.example');
$check('cors: no credentials',              $call($app, 'GET', '/api/items', $origin)->getHeader('Access-Control-Allow-Credentials') === null);
$check('cors: * for public API',            $allow($call($make(['cors_origins' => '*']), 'GET', '/api/items', $origin)) === '*');
$check('cors: empty paths → nothing',       $allow($call($make(['cors_origins' => '*', 'cors_paths' => '']), 'GET', '/', $origin)) === null);

// ── メンテナンスモード ──
$ip = ['REMOTE_ADDR' => '192.0.2.10'];
$check('maintenance: off without file',     $call($make(), 'GET', '/')->getStatus() === 200);
file_put_contents("$root/storage/maintenance", '');
$res = $call($make(), 'GET', '/', $ip);
$check('maintenance: 503 + default text',   $res->getStatus() === 503 && str_contains($res->getBody(), 'メンテナンス中'));
$check('maintenance: empty list blocks all', $res->getStatus() === 503);
$check('maintenance: listed IP passes',     $call($make(['ip_allowlist' => 'allow.txt']), 'GET', '/', $ip)->getStatus() === 200);
$check('maintenance: other IP blocked',     $call($make(['ip_allowlist' => 'allow.txt']), 'GET', '/', ['REMOTE_ADDR' => '192.0.2.11'])->getStatus() === 503);
file_put_contents("$root/storage/maintenance", "10時まで作業中です\n");
$res = $call($make(['cors_origins' => '*']), 'GET', '/api/items', ['HTTP_ACCEPT' => 'application/json']);
$check('maintenance: JSON + file message',  $res->getStatus() === 503 && str_contains($res->getBody(), '10時まで作業中です') && $allow($res) === '*');
$check('maintenance: not in error log',     !glob("$root/log/*.log") || !str_contains(implode('', array_map('file_get_contents', glob("$root/log/*.log"))), '503'));

exec('rm -rf ' . escapeshellarg($root));
exit($fail ? 1 : 0);
