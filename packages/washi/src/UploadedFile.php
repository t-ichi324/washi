<?php

namespace Washi;

/**
 * フォームで送られた 1 ファイル。`$r->file('name')` が返す（選ばれていなければ null）。複数（`name="photos[]"`）は `$r->files('photos')`。
 *
 *     // 画像: 中身が画像か・大きさ・正規のアップロードかを見て、ランダムな名前で保存する
 *     $f = $r->file('banner');
 *     if ($f && ($e = $f->imageError(2 << 20))) return back(['banner' => $e]);
 *     if ($f) $course->banner_file = $f->store(app()->path('public', 'uploads', 'banner'), prefix: "c{$course->id}-");
 *
 *     // それ以外: 一時ファイルをそのまま読む
 *     $f = $r->file('csv');
 *     if (!$f) return back(['csv' => 'ファイルを選んでください。']);
 *     if ($e = $f->error(5 << 20, ['csv', 'xlsx'])) return back(['csv' => $e]);
 *     Import::run($f->path);
 *
 * - `error()` / `imageError()` は問題が無ければ null、あれば利用者向けの日本語 1 文。文言は `UploadedFile::messages([...])` で差し替える
 * - 送られてきたファイル名（`name`）と MIME（`type`）は利用者が自由に書けるので、判定には使わない。
 *   画像の形式は中身（getimagesize）で見る。SVG はスクリプトを含められるので画像として受け付けない
 * - `store()` の拡張子は、画像なら中身から、それ以外は送られた名前から。php・html・svg・js・htaccess など、
 *   公開フォルダに置くと実行・解釈されうるものは拒否する。名前は常にランダム（送られた名前は使わない）
 * - 縮小・回転・DB への記録・古いファイルの削除はアプリの仕事
 */
final class UploadedFile
{
    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    private const IMAGE_LABELS = ['jpg' => 'JPEG', 'png' => 'PNG', 'gif' => 'GIF', 'webp' => 'WebP'];
    /** 公開フォルダに置くと実行・解釈されうる拡張子 */
    private const DANGEROUS = '/^(php\d*|phtml|pht|phps|phar|cgi|pl|py|rb|sh|asp|aspx|jsp|shtml|html?|xhtml|svgz?|js|mjs|htaccess|htpasswd|ini)$/';

    private static array $messages = [
        'too_large' => ':whatは :max 以下にしてください。',
        'partial'   => 'アップロードが途中で切れました。もう一度お試しください。',
        'server'    => 'サーバーの設定でファイルを受け取れませんでした（コード :code）。管理者に連絡してください。',
        'invalid'   => 'アップロードに失敗しました。もう一度お試しください。',
        'empty'     => 'ファイルが空です。',
        'extension' => ':list のファイルを選んでください。',
        'image'     => ':list の画像を選んでください。',
    ];

    public function __construct(
        /** 送られてきた名前（表示用。利用者が自由に書けるので判定・保存名に使わない） */
        public readonly string $name,
        /** 送られてきた MIME（同上） */
        public readonly string $type,
        /** 一時ファイルのパス。`store()` で移した後は無い */
        public readonly string $path,
        public readonly int $size,
        /** UPLOAD_ERR_* */
        public readonly int $errorCode,
    ) {}

    /** `$_FILES` の 1 件から。選ばれていない（UPLOAD_ERR_NO_FILE）・形が違うなら null */
    public static function from(mixed $f): ?self
    {
        if (!is_array($f) || !is_int($f['error'] ?? null) || $f['error'] === UPLOAD_ERR_NO_FILE) return null;
        return new self((string)($f['name'] ?? ''), (string)($f['type'] ?? ''), (string)($f['tmp_name'] ?? ''), (int)($f['size'] ?? 0), $f['error']);
    }

    /** `name="photos[]"` の `$_FILES` から、選ばれた分だけ。1 件の形なら 1 件 @return list<self> */
    public static function many(mixed $f): array
    {
        if (!is_array($f) || !isset($f['error'])) return [];
        if (!is_array($f['error'])) return ($one = self::from($f)) ? [$one] : [];
        $out = [];
        foreach ($f['error'] as $i => $error) {
            $one = self::from(['name' => $f['name'][$i] ?? '', 'type' => $f['type'][$i] ?? '', 'tmp_name' => $f['tmp_name'][$i] ?? '',
                               'size' => $f['size'][$i] ?? 0, 'error' => $error]);
            if ($one) $out[] = $one;
        }
        return $out;
    }

    /** 文言を差し替える（`public/index.php` で 1 回）。キー: too_large partial server invalid empty extension image */
    public static function messages(array $messages): void
    {
        self::$messages = $messages + self::$messages;
    }

    public function ok(): bool { return $this->errorCode === UPLOAD_ERR_OK; }

    /** 送られた名前の拡張子（小文字）。判定には使わない */
    public function extension(): string { return strtolower(pathinfo($this->name, PATHINFO_EXTENSION)); }

    /** 中身から見た画像の形式（jpg / png / gif / webp）。画像でなければ null */
    public function imageType(): ?string
    {
        if (!$this->ok() || !is_file($this->path)) return null;
        $info = @getimagesize($this->path);
        return $info ? (self::IMAGE_TYPES[$info[2]] ?? null) : null;
    }

    /**
     * 受け取れたか・正規のアップロードか・空でないか・$maxBytes 以下か（0 で見ない）・拡張子が $extensions のどれかか（空で見ない）。
     * 問題なければ null。拡張子は送られた名前で見るので、中身の保証ではない（中身は読み込む側で確かめる）
     */
    public function error(int $maxBytes = 0, array $extensions = []): ?string
    {
        if (($e = $this->check($maxBytes, 'ファイル')) !== null) return $e;
        $extensions = array_map('strtolower', $extensions);
        return $extensions && !in_array($this->extension(), $extensions, true)
            ? self::msg('extension', [':list' => implode('・', $extensions)]) : null;
    }

    /** error() に加えて、中身が $types（jpg png gif webp から）の画像か。問題なければ null */
    public function imageError(int $maxBytes = 0, array $types = ['jpg', 'png', 'gif', 'webp']): ?string
    {
        if (($e = $this->check($maxBytes, '画像')) !== null) return $e;
        $types = array_map(fn($t) => strtolower($t) === 'jpeg' ? 'jpg' : strtolower($t), $types);
        $type = $this->imageType();
        if ($type !== null && in_array($type, $types, true)) return null;
        return self::msg('image', [':list' => implode('・', array_map(fn($t) => self::IMAGE_LABELS[$t] ?? $t, $types))]);
    }

    /**
     * ランダムな名前で $dir に移し、ファイル名（パス無し）を返す。フォルダが無ければ作る。
     * 拡張子は $ext、無ければ画像なら中身から、それ以外は送られた名前から。$prefix は英数字・`-`・`_` だけ
     * @throws \RuntimeException 正規のアップロードでない・拡張子が危険・保存できない
     */
    public function store(string $dir, string $prefix = '', ?string $ext = null): string
    {
        if (!$this->ok() || !is_uploaded_file($this->path)) throw new \RuntimeException('正規のアップロードではないため保存しません');
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $prefix)) throw new \InvalidArgumentException("prefix に使えない文字があります: $prefix");
        $ext = strtolower($ext ?? $this->imageType() ?? $this->extension());
        if ($ext !== '' && (!preg_match('/^[a-z0-9]{1,10}$/', $ext) || preg_match(self::DANGEROUS, $ext))) {
            throw new \RuntimeException("この拡張子のファイルは保存しません: .$ext");
        }
        $name = $prefix . bin2hex(random_bytes(8)) . ($ext !== '' ? ".$ext" : '');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException("保存先のフォルダを作れません: $dir");
        if (!@move_uploaded_file($this->path, rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name)) {
            throw new \RuntimeException("保存できません（書き込み権限を確認してください）: $dir");
        }
        return $name;
    }

    /** php.ini のサイズ表記（8M / 512K / 1G / 数字）をバイト数に。0 や空は無制限 @internal */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        $n = (int)$value;
        return match (strtolower(substr($value, -1))) {
            'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n,
        };
    }

    /** 2MB・512KB のような表記 @internal */
    public static function formatBytes(int $bytes): string
    {
        return $bytes >= 1 << 20 ? round($bytes / (1 << 20), 1) . 'MB' : (int)ceil($bytes / 1024) . 'KB';
    }

    private function check(int $maxBytes, string $what): ?string
    {
        switch ($this->errorCode) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $ini = self::iniBytes((string)ini_get('upload_max_filesize'));
                $limit = $maxBytes > 0 && ($ini <= 0 || $maxBytes < $ini) ? $maxBytes : $ini;
                return self::msg('too_large', [':what' => $what, ':max' => self::formatBytes($limit)]);
            case UPLOAD_ERR_PARTIAL:
                return self::msg('partial');
            default:   // NO_TMP_DIR・CANT_WRITE・EXTENSION: 利用者には直せない
                return self::msg('server', [':code' => (string)$this->errorCode]);
        }
        if (!is_uploaded_file($this->path)) return self::msg('invalid');
        $size = (int)@filesize($this->path);
        if ($size === 0) return self::msg('empty');
        if ($maxBytes > 0 && $size > $maxBytes) return self::msg('too_large', [':what' => $what, ':max' => self::formatBytes($maxBytes)]);
        return null;
    }

    private static function msg(string $key, array $vars = []): string
    {
        return strtr(self::$messages[$key], $vars);
    }
}
