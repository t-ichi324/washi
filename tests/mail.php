<?php
/**
 * washi/mail。smoke.sh から呼ばれ、"ok <desc>" / "FAIL <desc>" を 1 行ずつ出す。
 * 実際には送らない: mail() の経路は sendmail_path を書き出しスクリプトに差し替えた子プロセスで確かめる。
 */
require __DIR__ . '/../vendor/autoload.php';

use Washi\Mail\Mail;

// 子プロセス側（mail() を通す）
if (($argv[1] ?? '') === 'deliver') {
    $ok = Mail::make()
        ->from('info@example.jp', '事務局')
        ->to('a@example.com', '山田太郎')->to(['b@example.com' => 'Doe, John', 'c@example.com'])
        ->cc('cc@example.com')->bcc('bcc@example.com')->replyTo('reply@example.jp')
        ->subject("{{name}} 様\r\nBcc: evil@example.com " . str_repeat('長い件名', 10))
        ->text("こんにちは {{name}}\n" . str_repeat('あ', 500))
        ->vars(['{{name}}' => '山田'])
        ->send();
    exit($ok ? 0 : 1);
}

$fail = 0;
$check = function (string $desc, bool $cond) use (&$fail) {
    if ($cond) { echo "ok $desc\n"; } else { echo "FAIL $desc\n"; $fail++; }
};

$tmp = sys_get_temp_dir() . '/washi-mail-' . getmypid();
@mkdir($tmp);
Washi\Log::to("$tmp/log");

// ── mail() に渡る内容 ──
file_put_contents("$tmp/sendmail.sh", "#!/bin/sh\necho \"ARGS: \$*\" > $tmp/args\ncat > $tmp/raw\n");
chmod("$tmp/sendmail.sh", 0755);
exec('MAIL_DRIVER=mail ' . escapeshellarg(PHP_BINARY) . ' -d sendmail_path=' . escapeshellarg("$tmp/sendmail.sh")
    . ' ' . escapeshellarg(__FILE__) . ' deliver', $out, $code);
$raw = str_replace("\r\n", "\n", (string)@file_get_contents("$tmp/raw"));
[$head, $body] = explode("\n\n", $raw, 2) + ['', ''];
$unfolded = preg_replace('/\n[ \t]+/', ' ', $head);
$header = function (string $name) use ($unfolded): string {
    return preg_match("/^$name: (.*)$/m", $unfolded, $m) ? $m[1] : '';
};
$decode = fn(string $v) => iconv_mime_decode($v, 0, 'UTF-8');

$check('deliver: send() returns true',      $code === 0);
$check('deliver: envelope from = From',     str_contains((string)@file_get_contents("$tmp/args"), '-finfo@example.jp'));
$check('deliver: From name encoded',        $decode($header('From')) === '事務局 <info@example.jp>');
$check('deliver: three To addresses',       substr_count($header('To'), '@') === 3 && str_contains($header('To'), '"Doe, John" <b@example.com>'));
$check('deliver: Cc / Bcc / Reply-To',      $header('Cc') === 'cc@example.com' && $header('Bcc') === 'bcc@example.com' && $header('Reply-To') === 'reply@example.jp');
$check('deliver: vars in subject',          str_starts_with($decode($header('Subject')), '山田 様 Bcc: evil@example.com 長い件名'));
$check('deliver: newline cannot add header', substr_count($unfolded, "\nBcc:") === 1);
$check('deliver: header lines <= 78',       max(array_map('strlen', explode("\n", $head))) <= 78);
$check('deliver: body lines <= 76',         max(array_map('strlen', explode("\n", $body))) <= 76);
$check('deliver: body decodes (CRLF)',      base64_decode(preg_replace('/\s/', '', $body)) === "こんにちは 山田\r\n" . str_repeat('あ', 500));

// ── log ドライバと失敗 ──
Mail::configure(['driver' => 'log', 'log_dir' => "$tmp/out", 'from' => 'default@example.jp']);
$read = function () use ($tmp): string {
    $files = glob("$tmp/out/*.txt");
    $text = implode('', array_map('file_get_contents', $files));
    array_map('unlink', $files);
    return $text;
};

$check('log: send() returns true',          Mail::make()->to('a@example.com')->cc('')->subject('S {{x}}')->text("1\n{{x}}")->vars(['{{x}}' => '{{y}}', '{{y}}' => 'z'])->send());
$text = $read();
$check('log: default from, no empty Cc',    str_contains($text, 'From: default@example.jp') && !str_contains($text, 'Cc:'));
$check('vars: single pass',                 str_contains($text, "Subject: S {{y}}\n\n1\n{{y}}"));

$m = Mail::make()->to('a@example.com,b@example.com')->subject('s');
$check('reject: comma separated To',        !$m->send() && str_contains((string)$m->error(), 'a@example.com,b@example.com'));
$check('reject: no To',                     !Mail::make()->cc('a@example.com')->send());
$check('reject: bad Cc stops whole mail',   !Mail::make()->to('a@example.com')->cc("x@example.com\r\nBcc: e@example.com")->send());
$check('reject: bad From',                  !Mail::make()->from('"a b"@example.com')->to('a@example.com')->send());
$check('reject: nothing written',           $read() === '');
$check('reject: logged',                    str_contains(implode('', array_map('file_get_contents', glob("$tmp/log/*.log"))), 'mail: '));
Mail::configure(['driver' => 'lgo']);
$check('reject: unknown driver never sends', !Mail::make()->to('a@example.com')->send());

exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
