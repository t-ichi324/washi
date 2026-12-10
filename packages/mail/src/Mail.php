<?php

namespace Washi\Mail;

/**
 * プレーンテキストのメールを PHP の mail() で送る。依存パッケージなし。
 *
 *   $ok = Mail::make()
 *       ->from('info@example.jp', '事務局')
 *       ->to('a@example.com', '山田太郎')->cc('b@example.com')
 *       ->subject('{{name}} 様')->text($body)->vars(['{{name}}' => '山田'])
 *       ->send();
 *
 * 送れなければ例外を投げずに false を返し、理由は error() とログに残る。
 * 設定は configure() の値が環境変数より優先:
 *   driver / MAIL_DRIVER        mail（既定） | log（送らずにファイルへ書き出す）
 *   from / MAIL_FROM            from() を呼ばないときの差出人
 *   from_name / MAIL_FROM_NAME
 *   log_dir / MAIL_LOG_DIR      log の出力先（Washi アプリなら既定で storage/mail）
 */
class Mail
{
    /** @var array<string,string> */
    private static array $config = [];

    /** @var array{string,string}|null [アドレス, 名前] */
    private ?array $from = null;
    /** @var array<string, list<array{string,string}>> */
    private array $recipients = ['To' => [], 'Cc' => [], 'Bcc' => [], 'Reply-To' => []];
    private string $subject = '';
    private string $body = '';
    /** @var array<string,mixed> */
    private array $vars = [];
    private ?string $error = null;

    public static function make(): static
    {
        return new static();
    }

    /** @param array<string,string> $config driver, from, from_name, log_dir */
    public static function configure(array $config): void
    {
        self::$config = $config + self::$config;
    }

    /** このクラスが受け付けるアドレスか（引用符付きや空白入りの形式は受け付けない） */
    public static function isAddress(string $address): bool
    {
        return preg_match('/^[^\s"(),:;<>@\[\]\\\\]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/D', $address) === 1
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function from(string $address, string $name = ''): static
    {
        $this->from = [trim($address), $name];
        return $this;
    }

    // to / cc / bcc / replyTo は呼ぶたびに追加する。'a@x' か ['a@x', 'b@x' => '名前']。空文字は無視。
    // "a@x,b@y" のようなカンマ区切りは不正なアドレス扱い（入力値で宛先が増えないように）
    public function to(string|array $address, string $name = ''): static      { return $this->add('To', $address, $name); }
    public function cc(string|array $address, string $name = ''): static      { return $this->add('Cc', $address, $name); }
    public function bcc(string|array $address, string $name = ''): static     { return $this->add('Bcc', $address, $name); }
    public function replyTo(string|array $address, string $name = ''): static { return $this->add('Reply-To', $address, $name); }

    public function subject(string $subject): static
    {
        $this->subject = $subject;
        return $this;
    }

    public function text(string $body): static
    {
        $this->body = $body;
        return $this;
    }

    /**
     * 件名と本文の差し込み。['{{name}}' => '山田']。置換は 1 回だけなので、値の中のタグは展開されない。
     *
     * @param array<string,mixed> $vars
     */
    public function vars(array $vars): static
    {
        $this->vars = $vars + $this->vars;
        return $this;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function send(): bool
    {
        $this->error = null;
        $from = $this->from ?? [self::setting('from', 'MAIL_FROM'), self::setting('from_name', 'MAIL_FROM_NAME')];

        if ($from[0] === '') return $this->fail('差出人がありません');
        if (!$this->recipients['To']) return $this->fail('宛先がありません');
        foreach (array_merge([$from], ...array_values($this->recipients)) as [$address]) {
            if (!self::isAddress($address)) return $this->fail('メールアドレスが正しくありません: ' . self::oneLine($address));
        }

        $vars    = array_map(fn($v) => (string)($v ?? ''), $this->vars);
        $subject = self::oneLine(strtr($this->subject, $vars));
        $body    = preg_replace('/\r\n|\r|\n/', "\r\n", strtr($this->body, $vars));

        $driver = strtolower(self::setting('driver', 'MAIL_DRIVER') ?: 'mail');
        return match ($driver) {
            'mail'  => $this->deliver($from, $subject, $body),
            'log'   => $this->writeLog($from, $subject, $body),
            default => $this->fail("MAIL_DRIVER が不正です: $driver"),
        };
    }

    private function add(string $field, string|array $address, string $name): static
    {
        foreach (is_array($address) ? $address : [$address => $name] as $key => $value) {
            [$a, $n] = is_int($key) ? [trim((string)$value), ''] : [trim($key), (string)$value];
            if ($a !== '') $this->recipients[$field][] = [$a, $n];
        }
        return $this;
    }

    private function deliver(array $from, string $subject, string $body): bool
    {
        $headers = ['From: ' . self::mailbox($from)];
        foreach (['Cc', 'Bcc', 'Reply-To'] as $field) {
            if ($this->recipients[$field]) $headers[] = "$field: " . self::mailboxes($this->recipients[$field]);
        }
        array_push($headers, 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64');

        // Envelope From を From と揃える（未指定だとサーバーのドメインになり SPF が揃わず、Gmail に届かないことがある）。
        // シェルに渡る値なので、記号の少ないアドレスのときだけ付ける
        $params = preg_match('/^[A-Za-z0-9._+=-]+@[A-Za-z0-9.-]+$/D', $from[0]) ? '-f' . $from[0] : '';

        $ok = @mail(
            self::mailboxes($this->recipients['To']),
            self::encode($subject),
            // 76 文字で改行する（1 行のままだと行長上限を超え、配送途中で分割されて DKIM が壊れる）
            chunk_split(base64_encode($body)),
            implode("\r\n", $headers),
            $params
        );
        return $ok ?: $this->fail('mail() が失敗しました');
    }

    private function writeLog(array $from, string $subject, string $body): bool
    {
        $dir = self::setting('log_dir', 'MAIL_LOG_DIR');
        if ($dir === '' && class_exists(\Washi\App::class)) {
            $app = \Washi\App::current();
            $dir = $app->path($app->config('storage'), 'mail');
        }
        if ($dir === '') return $this->fail('log の出力先（log_dir）がありません');
        if (!is_dir($dir)) @mkdir($dir, 0777, true);

        $show  = fn(array $m) => $m[1] === '' ? $m[0] : self::oneLine($m[1]) . " <{$m[0]}>";
        $lines = ['From: ' . $show($from)];
        foreach ($this->recipients as $field => $list) {
            if ($list) $lines[] = "$field: " . implode(', ', array_map($show, $list));
        }
        $lines[] = "Subject: $subject";

        $file = $dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.txt';
        $text = implode("\n", $lines) . "\n\n" . str_replace("\r\n", "\n", $body);
        return @file_put_contents($file, $text) !== false ?: $this->fail("書き出せません: $file");
    }

    private function fail(string $reason): bool
    {
        $this->error = $reason;
        $context = ['to' => array_column($this->recipients['To'], 0), 'subject' => $this->subject];
        if (class_exists(\Washi\Log::class)) \Washi\Log::error("mail: $reason", $context);
        else error_log("mail: $reason " . json_encode($context, JSON_UNESCAPED_UNICODE));
        return false;
    }

    private static function setting(string $key, string $env): string
    {
        return (string)(self::$config[$key] ?? $_ENV[$env] ?? (getenv($env) ?: ''));
    }

    /** ヘッダーに入れる値から改行などの制御文字を取り除く */
    private static function oneLine(string $value): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    private static function mailboxes(array $list): string
    {
        return implode(",\r\n ", array_map(self::mailbox(...), $list));
    }

    /** @param array{string,string} $mailbox */
    private static function mailbox(array $mailbox): string
    {
        [$address, $name] = $mailbox;
        $name = self::oneLine($name);
        if ($name === '') return $address;

        $phrase = self::encode($name);
        // 記号を含む ASCII の名前は引用符で囲む（"Doe, John" が 2 宛先に分かれないように）
        if ($phrase === $name && !preg_match('/^[A-Za-z0-9 _-]+$/D', $name)) $phrase = '"' . addcslashes($name, '"\\') . '"';
        return $phrase . (strlen($phrase) + strlen($address) > 60 ? "\r\n " : ' ') . "<$address>";
    }

    /** 非 ASCII や長い値は RFC 2047 でエンコードし、文字の途中で切らずに折り返す */
    private static function encode(string $value): string
    {
        if (!preg_match('/[^\x20-\x7E]|=\?/', $value) && strlen($value) <= 70) return $value;

        $chunks = [''];
        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            if (strlen($chunks[array_key_last($chunks)] . $char) > 39) $chunks[] = '';
            $chunks[array_key_last($chunks)] .= $char;
        }
        return implode("\r\n ", array_map(fn($c) => '=?UTF-8?B?' . base64_encode($c) . '?=', $chunks));
    }
}
