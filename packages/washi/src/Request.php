<?php

namespace Washi;

/**
 * The current HTTP request as a value object (built once from PHP globals by App).
 *
 * Input access is unified: GET + POST + JSON body, in that precedence, via typed getters:
 *   $r->input('name')  mixed          $r->str('name')   string (trimmed, arrays collapsed)
 *   $r->int('id')      int            $r->float('x')    float
 *   $r->bool('flag')   bool           $r->arr('tags')   array
 *   $r->all()          array          $r->only([...])   array   $r->file('upload') ?UploadedFile
 *   $r->validate(['title' => 'required|max:100'])   validated array, or back() with errors (ValidationException)
 * Handlers receive it as the first argument when they declare a `Request` parameter;
 * page code can also call the `request()` helper.
 */
class Request
{
    private ?array $inputs = null;
    private array $attributes = [];

    public function __construct(
        public readonly string $method,
        /** Path relative to the front controller, always starting with '/', no query string. */
        public readonly string $path,
        /** URL prefix when the app lives in a sub-directory ('' at web root). */
        public readonly string $basePath,
        public readonly array $query,
        public readonly array $post,
        public readonly array $cookies,
        public readonly array $files,
        public readonly array $server,
        private readonly ?string $rawBody = null,
    ) {}

    public static function fromGlobals(): self
    {
        $server = $_SERVER;
        $scriptName = $server['SCRIPT_NAME'] ?? '/index.php';
        $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        $uri = $server['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?? '/';

        // .htaccess で public/ へ内部転送していると、SCRIPT_NAME は
        // /app/public/index.php なのに URL は /app/... になる。
        // その場合 basePath をそのまま剥がせないので、末尾の public/ を落として試す。
        if ($basePath !== '' && !str_starts_with($path, $basePath)) {
            $parent = preg_replace('#/[^/]+$#', '', $basePath);
            if ($parent !== $basePath && ($parent === '' || str_starts_with($path, $parent))) {
                $basePath = $parent;
            }
        }
        if ($basePath !== '' && str_starts_with($path, $basePath)) $path = substr($path, strlen($basePath));
        if ($path !== '' && str_starts_with($path, '/index.php')) $path = substr($path, 10);
        $path = '/' . trim(rawurldecode($path), '/');

        $method = strtoupper($server['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'POST' && isset($_POST['_method'])) {
            $override = strtoupper((string)$_POST['_method']);
            if (in_array($override, ['PUT', 'PATCH', 'DELETE'], true)) $method = $override;
        }
        return new self($method, $path, $basePath, $_GET, $_POST, $_COOKIE, $_FILES, $server);
    }

    /** For tests / CLI: build a request by hand. */
    public static function create(string $method, string $path, array $query = [], array $post = [], array $server = [], ?string $body = null): self
    {
        $url = parse_url($path);
        if (!empty($url['query'])) { parse_str($url['query'], $q); $query = $q + $query; }
        return new self(strtoupper($method), '/' . trim($url['path'] ?? '/', '/'), '', $query, $post, [], [], $server + ['REQUEST_METHOD' => $method], $body);
    }

    // ── path ─────────────────────────────────────────────────────────────

    /** @return string[] path split on '/', empty for the root */
    public function segments(): array
    {
        return $this->path === '/' ? [] : explode('/', ltrim($this->path, '/'));
    }

    public function is(string $method): bool { return $this->method === strtoupper($method); }
    public function isGet(): bool  { return $this->method === 'GET' || $this->method === 'HEAD'; }
    public function isPost(): bool { return $this->method === 'POST'; }
    public function isWrite(): bool { return in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true); }

    // ── inputs ───────────────────────────────────────────────────────────

    public function all(): array
    {
        if ($this->inputs === null) {
            $json = [];
            if ($this->isJson()) {
                $raw = $this->rawBody ?? (@file_get_contents('php://input') ?: '');
                $decoded = $raw !== '' ? json_decode($raw, true) : null;
                if (is_array($decoded)) $json = $decoded;
            }
            $this->inputs = array_merge($this->query, $this->post, $json);
        }
        return $this->inputs;
    }

    /**
     * Validate the input; on failure throws ValidationException, which App answers with back() (or JSON 422).
     *   $data = $r->validate(['title' => 'required|max:100'], ['title' => 'タイトル']);
     * @param array<string,string|array> $rules  see Validator::make()
     * @return array<string,mixed> the ruled fields that were sent (trimmed)
     */
    public function validate(array $rules, array $labels = []): array
    {
        return Validator::make($this, $rules, $labels)->orFail();
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    public function only(array $keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    public function str(string $key, string $default = ''): string
    {
        $v = Cast::ensureScalar($this->input($key));
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    public function int(string $key, int $default = 0): int     { return Cast::asInt($this->input($key), $default); }
    public function float(string $key, float $default = 0.0): float { return Cast::asFloat($this->input($key), $default); }
    public function bool(string $key, bool $default = false): bool  { return Cast::asBool($this->input($key), $default); }
    public function arr(string $key, array $default = []): array    { return Cast::asArray($this->input($key), $default); }

    /** 送られた 1 ファイル（UploadedFile）。選ばれていなければ null。確かめ方・保存の仕方は UploadedFile */
    public function file(string $key): ?UploadedFile
    {
        return UploadedFile::from($this->files[$key] ?? null);
    }

    /** `name="photos[]"` の複数ファイル。選ばれた分だけ @return list<UploadedFile> */
    public function files(string $key): array
    {
        return UploadedFile::many($this->files[$key] ?? null);
    }

    public function cookie(string $key, ?string $default = null): ?string
    {
        return isset($this->cookies[$key]) ? (string)$this->cookies[$key] : $default;
    }

    // ── headers / meta ───────────────────────────────────────────────────

    public function header(string $name, ?string $default = null): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($this->server[$key])) return (string)$this->server[$key];
        $plain = strtoupper(str_replace('-', '_', $name));
        return isset($this->server[$plain]) ? (string)$this->server[$plain] : $default;
    }

    public function isJson(): bool     { return str_contains((string)($this->server['CONTENT_TYPE'] ?? ''), 'application/json'); }
    public function isAjax(): bool     { return strtolower((string)($this->server['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'; }
    public function wantsJson(): bool  { return str_contains((string)($this->server['HTTP_ACCEPT'] ?? ''), 'application/json') || $this->isJson(); }
    public function isHttps(): bool
    {
        $h = $this->server['HTTPS'] ?? '';
        return ($h !== '' && $h !== 'off') || strtolower((string)($this->server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public function host(): string { return (string)($this->server['HTTP_HOST'] ?? 'localhost'); }
    public function referer(): ?string { return $this->server['HTTP_REFERER'] ?? null; }
    public function userAgent(): string { return (string)($this->server['HTTP_USER_AGENT'] ?? ''); }

    /**
     * Client IP. Defaults to REMOTE_ADDR. Proxy headers are read only when REMOTE_ADDR is in $trustedProxies
     * (comma list of IPs / CIDR ranges, or '*' to trust any).
     * $proxyHeader names a single-value header that the proxy always overwrites (e.g. 'CF-Connecting-IP' behind
     * Cloudflare). Without it only X-Forwarded-For is used: a proxy passes unknown headers through as the client
     * wrote them, so none is trusted unless named.
     */
    public function ip(string $trustedProxies = '', string $proxyHeader = ''): string
    {
        $remote = (string)($this->server['REMOTE_ADDR'] ?? '');
        if ($trustedProxies === '') return $remote;

        $any = trim($trustedProxies) === '*';
        $list = array_filter(array_map('trim', explode(',', $trustedProxies)));
        $trusted = function (string $ip) use ($list): bool {
            foreach ($list as $entry) {
                if (IpAllowlist::matches($ip, $entry)) return true;
            }
            return false;
        };
        if (!$any && !$trusted($remote)) return $remote;

        if ($proxyHeader !== '') {
            $ip = trim((string)($this->server['HTTP_' . strtoupper(str_replace('-', '_', $proxyHeader))] ?? ''));
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        // 右端（直近の中継役が足した値）から見て、最初の信頼していないアドレスが送信元。左側は利用者が自由に書ける
        foreach (array_reverse(explode(',', (string)($this->server['HTTP_X_FORWARDED_FOR'] ?? ''))) as $ip) {
            $ip = trim($ip);
            if (!filter_var($ip, FILTER_VALIDATE_IP)) break;
            if ($any || !$trusted($ip)) return $ip;
        }
        return $remote;
    }

    /** Absolute URL of the current request (scheme + host + basePath + path + query) */
    public function url(bool $withQuery = true): string
    {
        $u = ($this->isHttps() ? 'https' : 'http') . '://' . $this->host() . $this->basePath . $this->path;
        $qs = (string)($this->server['QUERY_STRING'] ?? '');
        return ($withQuery && $qs !== '') ? "$u?$qs" : $u;
    }

    // ── per-request attributes (middleware → handler hand-off) ──────────

    public function with(string $key, mixed $value): static
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    public function attr(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }
}
