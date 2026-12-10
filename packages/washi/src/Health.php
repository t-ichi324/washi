<?php

namespace Washi;

use Washi\Db\Db;

/**
 * 状態確認の窓口 `GET /_health`。複数のアプリを 1 か所から巡回して、エラーの有無を確かめるためのもの。
 *
 * `.env` に `HEALTH_TOKEN`（16 文字以上）を書くと有効になる。無ければ `/_health` は普通の 404。
 *     HEALTH_TOKEN=長いランダム文字列        ← 呼ぶ側はヘッダ `X-Health-Token` で送る
 *     HEALTH_IPS=203.0.113.10               ← 任意。カンマ区切りの IP / CIDR。空なら IP では絞らない
 *     HEALTH_TOKEN_QUERY=true               ← 任意。`/_health?token=…` でも受ける（ブラウザで開く用）。URL はサーバーのログや
 *                                              履歴に残るので HEALTH_IPS と組み合わせる。Washi のアクセスログでは token を *** に伏せる
 * トークン・IP・メソッドが合わなければ、存在しない URL と同じ 404 を返す（窓口があることを知らせない）。
 * 認証は App が行い、ここは中身を作るだけ。集計期間は `?hours=48`（1〜168、既定 24）か、
 * `?since=2026-12-10 10:00:00`（日時か UNIX 時刻。その時刻より後。7 日より前は 7 日前に丸める）。
 * 巡回する側は、前回の応答の `checked_at` を次の `since` に渡せば、期間が重ならず取りこぼしも無い。
 *
 * 返す JSON（`v` は形式の版。形を変えたら上げる）:
 *     { v, app, status: ok|warn|error, checked_at, tz（+09:00 など。checked_at・since・ログの時刻の時差）, since, php, maintenance,
 *       db: {status: ok|error|none},
 *       log: {error, warning, unparsed, writable, top: [{level, message, count, first, last, fp}]} | null（stderr のとき）,
 *       checks: {名前: {status, …}} }
 *
 * - `status` は全項目のうち最も悪いもの。error: エラーログ・ログを書き込めない（`writable: false`）・DB 接続失敗・check の error。
 *   warn: 読めないログ行・メンテナンス中・check の warn。警告ログ（403 / 404 など日常的に出るもの）は件数だけで status は変えない
 * - ログは `Log::parse()` で読む。読めない行は `unparsed` に数えて warn にする（書式が変わっても「0 件で正常」と黙らない）
 * - `message` は同じ種類をまとめるため、メールアドレス・4 桁以上の数字・長い 16 進を伏せた 1 行目だけ。ctx（パスやトレース）は返さない。
 *   `fp` はその指紋で、集約側が「初めて見るエラー」を判定するのに使う
 *
 * アプリ固有の確認は `public/index.php`（new App の後）で足す:
 *     Washi\Health::check('backup', function () {
 *         $hours = intdiv(time() - (int)@filemtime(app()->path('storage', 'backup', 'latest.db')), 3600);
 *         return ['status' => $hours > 48 ? 'error' : 'ok', 'hours' => $hours];
 *     });
 * 戻り値は配列（`status` は ok / warn / error、省略で ok。他のキーはそのまま返す）か bool（false で error）。例外は error。
 */
final class Health
{
    public const VERSION = 1;
    private const TOP = 10;
    private const MAX_HOURS = 168;
    private const RANK = ['ok' => 0, 'warn' => 1, 'error' => 2];

    /** @var array<string, callable> */
    private static array $checks = [];

    /** アプリ固有の確認を足す（同じ名前なら置き換え） */
    public static function check(string $name, callable $fn): void
    {
        self::$checks[$name] = $fn;
    }

    /** 登録した確認を全部消す（テスト用） */
    public static function clearChecks(): void
    {
        self::$checks = [];
    }

    /** `/_health` の中身。認証済みの前提で呼ぶ */
    /** @param string|null $since 日時か UNIX 時刻。指定があれば $hours より優先。読めなければ $hours を使う */
    public static function report(App $app, int $hours = 24, ?string $since = null): array
    {
        $now = time();
        $from = $since !== null && $since !== '' ? (ctype_digit($since) ? (int)$since : strtotime($since)) : false;
        $since = $from !== false
            ? max($now - self::MAX_HOURS * 3600, min($now, $from))
            : $now - max(1, min(self::MAX_HOURS, $hours)) * 3600;

        $maintenance = is_file($app->path((string)$app->config('storage', 'storage'), 'maintenance'));
        $log = self::scanLog(date('Y-m-d H:i:s', $since), $now);
        $db = self::db();
        $checks = [];
        foreach (self::$checks as $name => $fn) $checks[$name] = self::runCheck($fn);

        $status = 'ok';
        $raise = function (string $s) use (&$status): void {
            if (self::RANK[$s] > self::RANK[$status]) $status = $s;
        };
        if ($log !== null && $log['error'] > 0) $raise('error');
        if ($log !== null && $log['unparsed'] > 0) $raise('warn');
        if ($log !== null && !$log['writable']) $raise('error');
        if ($db['status'] === 'error') $raise('error');
        if ($maintenance) $raise('warn');
        foreach ($checks as $c) $raise($c['status']);

        return [
            'v'           => self::VERSION,
            'app'         => Env::get('APP_NAME', '') ?: basename($app->root()),
            'status'      => $status,
            'checked_at'  => date('Y-m-d H:i:s', $now),
            'tz'          => date('P', $now),
            'since'       => date('Y-m-d H:i:s', $since),
            'php'         => PHP_VERSION,
            'maintenance' => $maintenance,
            'db'          => $db,
            'log'         => $log,
            'checks'      => $checks ?: new \stdClass(),   // 空でも JSON は {} にそろえる
        ];
    }

    /** 同じ種類のメッセージを 1 つにまとめるための形。個人情報や ID を伏せ、長さを抑える */
    public static function normalize(string $message): string
    {
        $message = (string)preg_replace('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', '<email>', $message);
        $message = (string)preg_replace('/\b[0-9a-f]{16,}\b/i', '<hex>', $message);
        $message = (string)preg_replace('/\d{4,}/', '#', $message);   // 電話番号・ID・日時。403 や行番号は残す
        return mb_strimwidth($message, 0, 200, '…');
    }

    /** 期間内の日付.log を数える。stderr に出しているなら null */
    private static function scanLog(string $since, int $now): ?array
    {
        $dir = Log::dir();
        if ($dir === null) return null;

        $counts = ['error' => 0, 'warning' => 0];
        $unparsed = 0;
        $groups = [];
        $last = date('Y-m-d', $now);
        for ($day = substr($since, 0, 10); $day <= $last; $day = date('Y-m-d', strtotime("$day +1 day"))) {
            $fh = @fopen("$dir/$day.log", 'r');
            if ($fh === false) continue;
            $time = "$day 00:00:00";   // 読めない行は直前の行の時刻とみなし、期間外なら数えない
            while (($line = fgets($fh)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') continue;
                $entry = Log::parse($line);
                if ($entry === null) {
                    if ($time > $since) $unparsed++;
                    continue;
                }
                $time = $entry['time'];
                $level = $entry['level'];
                if ($time <= $since || !isset($counts[$level])) continue;   // since ちょうどは前回の期間に入っている

                $counts[$level]++;
                $message = self::normalize($entry['message']);
                $fp = substr(sha1("$level|$message"), 0, 12);
                $groups[$fp] ??= ['level' => $level, 'message' => $message, 'count' => 0, 'first' => $time, 'last' => $time, 'fp' => $fp];
                $groups[$fp]['count']++;
                $groups[$fp]['last'] = $time;
            }
            fclose($fh);
        }

        // エラーを先に、次に件数の多い順、同数なら新しい順
        usort($groups, fn($a, $b) => [$b['level'] === 'error', $b['count'], $b['last']] <=> [$a['level'] === 'error', $a['count'], $a['last']]);
        return $counts + ['unparsed' => $unparsed, 'writable' => self::writable($dir), 'top' => array_slice($groups, 0, self::TOP)];
    }

    /** ログを書き込めるか。フォルダがまだ無ければ、作れるか（親に書き込めるか）。書けないとエラーが記録されず「0 件で正常」に見える */
    private static function writable(string $dir): bool
    {
        if (is_dir($dir)) return is_writable($dir);
        for ($parent = dirname($dir); !is_dir($parent) && $parent !== dirname($parent); $parent = dirname($parent));
        return is_writable($parent);
    }

    /** 既定の接続で SELECT 1。DB を使っていないアプリ（SQLite のファイルが無い）は none で、ファイルも作らない */
    private static function db(): array
    {
        if (!Db::hasConnection()) return ['status' => 'none'];
        $conn = Db::connection();
        if ($conn->isSqlite()) {
            $path = (string)$conn->getSqlitePath();
            if ($path !== ':memory:' && !is_file($path)) return ['status' => 'none'];
        }
        try {
            $conn->getPdo()->query('SELECT 1');
            return ['status' => 'ok'];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => get_class($e) . ': ' . $e->getMessage()];
        }
    }

    private static function runCheck(callable $fn): array
    {
        try {
            $result = $fn();
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => get_class($e) . ': ' . $e->getMessage()];
        }
        if (is_bool($result)) return ['status' => $result ? 'ok' : 'error'];
        if (!is_array($result)) return ['status' => 'ok', 'value' => $result];
        $status = $result['status'] ?? 'ok';
        if (!is_string($status) || !isset(self::RANK[$status])) {
            return ['status' => 'error', 'message' => 'status は ok / warn / error のどれかにしてください'] + $result;
        }
        return ['status' => $status] + $result;
    }
}
