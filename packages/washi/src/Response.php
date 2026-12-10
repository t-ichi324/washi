<?php

namespace Washi;

use Washi\Db\Paginated;

/**
 * HTTP response value object. Handlers may return one of these, or any plain value
 * that Response::from() converts: string → HTML, array/object → JSON, null → 204.
 *
 *   Response::html('<p>hi</p>')            Response::json($data, 201)
 *   Response::redirect('/path')            Response::text('plain')
 *   Response::file('/abs/path', 'name.pdf') Response::download($content, 'name.csv')
 *   Response::stream(fn() => ..., 'name.csv')   書きながら送る（大きな CSV など）
 *   Response::empty(204)
 * Chain `->status(404)->header('X-Foo', 'bar')`.
 */
class Response
{
    /** 理由句。ステータス行に必ず付けて送る（Apache は理由句の無い未登録コード、例えば 419 を 500 に置き換えるため） */
    private const REASONS = [
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content', 206 => 'Partial Content',
        301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
        307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 406 => 'Not Acceptable', 409 => 'Conflict', 410 => 'Gone',
        413 => 'Content Too Large', 415 => 'Unsupported Media Type', 419 => 'Page Expired',
        422 => 'Unprocessable Content', 429 => 'Too Many Requests',
        500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway',
        503 => 'Service Unavailable', 504 => 'Gateway Timeout',
    ];

    /** @var array<string,string> */
    private array $headers = [];
    private ?string $filePath = null;
    private bool $deleteFileAfterSend = false;
    private ?\Closure $streamer = null;
    /** @var list<array{0:string,1:string,2:array}> */
    private array $pendingCookies = [];

    public function __construct(private string $body = '', private int $status = 200, array $headers = [])
    {
        foreach ($headers as $k => $v) $this->header($k, $v);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200, int $flags = 0): self
    {
        $json = json_encode($data, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new \RuntimeException('json_encode failed: ' . json_last_error_msg());
        return new self($json, $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function redirect(string $location, int $status = 302): self
    {
        return new self('', $status, ['Location' => $location]);
    }

    public static function empty(int $status = 204): self
    {
        return new self('', $status);
    }

    /**
     * Convert whatever a handler returned into a Response (the return-value convention).
     * Applied at every step of the middleware chain, so `$next($r)` always yields a Response.
     */
    public static function from(mixed $result): self
    {
        return match (true) {
            $result instanceof self          => $result,
            $result === null                 => self::empty(204),
            is_string($result)               => self::html($result),
            $result instanceof \Stringable   => self::html((string)$result),
            is_int($result) && $result >= 100 && $result <= 599 => self::empty($result),   // それ以外の数（件数など）は JSON
            $result instanceof Paginated     => self::json([
                'data' => $result->toArray(), 'total' => $result->total, 'page' => $result->currentPage,
                'per_page' => $result->perPage, 'last_page' => $result->lastPage,
            ]),
            is_object($result) && !($result instanceof \JsonSerializable) && method_exists($result, 'toArray')
                                             => self::json($result->toArray()),
            default                          => self::json($result),
        };
    }

    /** Stream an existing file (Content-Type sniffed; attachment when $downloadName given) */
    public static function file(string $path, ?string $downloadName = null, bool $deleteAfterSend = false): self
    {
        if (!is_file($path)) throw new HttpException(404, 'File not found');
        $r = new self('', 200, ['Content-Type' => self::mimeOf($path), 'Content-Length' => (string)filesize($path)]);
        $r->filePath = $path;
        $r->deleteFileAfterSend = $deleteAfterSend;
        if ($downloadName !== null) $r->attachment($downloadName);
        return $r;
    }

    /** Send in-memory content as a download */
    public static function download(string $content, string $filename, ?string $mime = null): self
    {
        return (new self($content, 200, ['Content-Type' => $mime ?? self::mimeByExt($filename)]))->attachment($filename);
    }

    /**
     * 書きながら送る（DB の数万行を CSV にするなど）。全体をメモリに載せない。$write は echo か php://output へ書く:
     *     return Response::stream(function () {
     *         $out = fopen('php://output', 'w');
     *         fwrite($out, "\xEF\xBB\xBF");                         // Excel 用の BOM
     *         Item::query()->orderBy('id')->chunk(1000, function ($rows) use ($out) {
     *             foreach ($rows as $i) fputcsv($out, [$i->id, $i->name]);
     *         });
     *     }, '一覧.csv');
     * - $downloadName を渡すと添付ファイル（Content-Type は拡張子から、$mime で指定も可）。null ならその場に表示
     * - 書き始めた後はエラー画面に切り替えられない。途中の例外はログに残してそこで打ち切る（受け取った側は途中までのファイルになる）。
     *   失敗しうる確認（権限・件数・入力）は stream() を返す前に済ませる
     * - 書く前にセッションを閉じる（ダウンロード中も同じ利用者の他の画面が待たされない）。実行時間の上限は外す
     */
    public static function stream(callable $write, ?string $downloadName = null, ?string $mime = null): self
    {
        $type = $mime ?? ($downloadName !== null ? self::mimeByExt($downloadName) : 'application/octet-stream');
        $r = new self('', 200, ['Content-Type' => $type, 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no']);
        $r->streamer = \Closure::fromCallable($write);
        if ($downloadName !== null) $r->attachment($downloadName);
        return $r;
    }

    // ── fluent ───────────────────────────────────────────────────────────

    public function status(int $status): static { $this->status = $status; return $this; }
    public function header(string $name, string $value): static { $this->headers[$name] = $value; return $this; }
    public function withoutHeader(string $name): static { unset($this->headers[$name]); return $this; }
    public function body(string $body): static { $this->body = $body; return $this; }
    public function attachment(string $filename): static
    {
        return $this->header('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($filename));
    }
    public function cookie(string $name, string $value, int $ttlSeconds = 0, array $options = []): static
    {
        $opts = ['path' => '/', 'httponly' => true, 'samesite' => 'Lax'] + $options;
        if ($ttlSeconds > 0) $opts['expires'] = time() + $ttlSeconds;
        $this->pendingCookies[] = [$name, $value, $opts];
        return $this;
    }

    public function getStatus(): int { return $this->status; }
    public function getBody(): string { return $this->body; }
    public function getHeaders(): array { return $this->headers; }
    public function getHeader(string $name): ?string { return $this->headers[$name] ?? null; }
    public function isRedirect(): bool { return isset($this->headers['Location']); }

    /** Reason phrase for a status code ('' when unknown) */
    public static function reason(int $status): string
    {
        return self::REASONS[$status] ?? '';
    }

    /** Write status, headers and body to the SAPI. */
    public function send(): void
    {
        Session::close();
        if (!headers_sent()) {
            // http_response_code() は番号しか渡さないため、mod_php は未登録の 419 を 500 に変える。行ごと送る
            $protocol = preg_match('#^HTTP/\d(\.\d)?$#', (string)($_SERVER['SERVER_PROTOCOL'] ?? '')) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
            header("$protocol {$this->status} " . (self::reason($this->status) ?: 'Status'), true, $this->status);
            foreach ($this->headers as $k => $v) header("$k: $v");
            foreach ($this->pendingCookies as [$n, $v, $o]) setcookie($n, $v, $o);
        }
        if ($this->streamer !== null || $this->filePath !== null) {
            while (ob_get_level() > 0 && @ob_end_flush());   // 溜めずにそのまま送る（output_buffering=On だと全体がメモリに載る）
        }
        if ($this->streamer !== null) {
            @set_time_limit(0);
            try {
                ($this->streamer)();
            } catch (\Throwable $e) {
                Log::exception($e, 'Stream aborted');
            }
            flush();
            return;
        }
        if ($this->filePath !== null) {
            readfile($this->filePath);
            if ($this->deleteFileAfterSend) @unlink($this->filePath);
            return;
        }
        echo $this->body;
    }

    public static function mimeOf(string $path): string
    {
        if (function_exists('finfo_open')) {
            $f = finfo_open(FILEINFO_MIME_TYPE);
            $m = $f ? finfo_file($f, $path) : false;
            if ($f) finfo_close($f);
            if ($m) return $m;
        }
        return self::mimeByExt($path);
    }

    public static function mimeByExt(string $filename): string
    {
        static $map = [
            'txt' => 'text/plain', 'csv' => 'text/csv', 'pdf' => 'application/pdf', 'html' => 'text/html', 'htm' => 'text/html',
            'css' => 'text/css', 'js' => 'application/javascript', 'json' => 'application/json', 'xml' => 'application/xml',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'svg' => 'image/svg+xml',
            'webp' => 'image/webp', 'ico' => 'image/x-icon', 'zip' => 'application/zip', 'gz' => 'application/gzip',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
            'ttf' => 'font/ttf', 'otf' => 'font/otf', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        ];
        return $map[strtolower(pathinfo($filename, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}
