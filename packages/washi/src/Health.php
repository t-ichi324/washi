<?php

namespace Washi;

use Washi\Db\Db;

/**
 * `GET /_health` の中身。複数のアプリを 1 か所（washi-mimamori など）から巡回して、エラーの有無を確かめるためのもの。
 * 有効化・認証・404 は App（`healthResponse`）。仕様は AI.md §2「状態確認」、理由は §11。
 *
 * 期間は `?since=日時|UNIX 時刻`（その時刻より後。既定・読めなければ直近 24 時間、7 日より前は 7 日前に丸める）。
 * 巡回側は前回の `checked_at` を次の `since` に渡せば、期間が重ならず取りこぼしも無い。
 *
 *     { v, app, status: ok|warn|error, checked_at, tz, since, php, maintenance,
 *       db: {status: ok|error|none}, log: {error, warning, unparsed, writable, top: [{level, message, count, first, last, fp}]} | null,
 *       checks: {名前: {status, …}} }
 *
 * アプリ固有の確認は `Health::check('backup', fn() => ['status' => 'warn', 'hours' => 50])`。
 * 戻り値は配列（`status` 省略で ok。他のキーはそのまま返す）か bool（false で error）。例外は error。
 *
 * `HEALTH_LOGS=true` なら `GET /_health/logs` でログ置き場の直下のファイル一覧、`?file=名前&offset=バイト` で中身を
 * そのまま返す（logFiles / logChunk）。ファイル名の付け方・書式は見ない。読み解き・保存・表示は巡回側の仕事。
 */
final class Health
{
    public const VERSION = 1;
    public const LOG_CHUNK = 262144;   // logChunk が 1 回に返す上限（バイト）
    private const TOP = 10;
    private const DEFAULT_HOURS = 24;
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

    /** 認証済みの前提で呼ぶ。$since は日時か UNIX 時刻 */
    public static function report(App $app, ?string $since = null): array
    {
        $now = time();
        $from = $since !== null && $since !== '' ? (ctype_digit($since) ? (int)$since : strtotime($since)) : false;
        $since = $from !== false
            ? max($now - self::MAX_HOURS * 3600, min($now, $from))
            : $now - self::DEFAULT_HOURS * 3600;

        $maintenance = is_file($app->path((string)$app->config('storage', 'storage'), 'maintenance'));
        $log = self::scanLog(date('Y-m-d H:i:s', $since), $now);
        $db = self::db();
        $checks = array_map(self::runCheck(...), self::$checks);

        // 警告ログ（403 / 404 など日常的に出るもの）は件数だけで status を変えない
        $ranks = [0, $maintenance ? 1 : 0, $db['status'] === 'error' ? 2 : 0, ...array_map(fn($c) => self::RANK[$c['status']], $checks)];
        if ($log !== null) $ranks[] = $log['error'] > 0 || !$log['writable'] ? 2 : ($log['unparsed'] > 0 ? 1 : 0);

        return [
            'v'           => self::VERSION,
            'app'         => Env::get('APP_NAME', '') ?: basename($app->root()),
            'status'      => array_search(max($ranks), self::RANK, true),
            'checked_at'  => date('Y-m-d H:i:s', $now),
            'tz'          => date('P', $now),   // checked_at・since・ログの時刻の時差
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

    /** ログ置き場の直下のファイル（名前順）。フォルダ・リンク・ドットで始まるものは出さない */
    public static function logFiles(string $dir): array
    {
        $files = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            $path = "$dir/$name";
            if (!self::logName($name) || !is_file($path) || is_link($path)) continue;
            $files[] = ['name' => $name, 'size' => filesize($path), 'mtime' => date('Y-m-d H:i:s', filemtime($path))];
        }
        return $files;
    }

    /**
     * $name の $offset バイト目から最大 LOG_CHUNK バイト。行の途中では切らない（書きかけの最終行は次回）。
     * 無い・一覧に出ない名前は null。size が前回の next より小さければ、ファイルが作り直されている
     * @return array{data: string, size: int, next: int}|null
     */
    public static function logChunk(string $dir, string $name, int $offset): ?array
    {
        $path = "$dir/$name";
        if (!self::logName($name) || !is_file($path) || is_link($path) || ($fh = @fopen($path, 'rb')) === false) return null;
        $size = (int)filesize($path);
        $offset = max(0, min($offset, $size));
        fseek($fh, $offset);
        $data = (string)fread($fh, self::LOG_CHUNK);
        fclose($fh);
        $cut = strrpos($data, "\n");
        if ($cut !== false) $data = substr($data, 0, $cut + 1);
        elseif (strlen($data) < self::LOG_CHUNK) $data = '';   // 改行の無い長すぎる 1 行だけは途中で切って返す
        return ['data' => $data, 'size' => $size, 'next' => $offset + strlen($data)];
    }

    /** 直下のファイル名だけ（/ \\ .. 先頭のドットを含まない） */
    private static function logName(string $name): bool
    {
        return preg_match('/\A[\w-][\w.-]*\z/', $name) === 1;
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
