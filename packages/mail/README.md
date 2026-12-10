# washi/mail

プレーンテキストのメールを PHP の `mail()` で送る任意パッケージ。依存なしで、Washi 以外でも使える。

```php
use Washi\Mail\Mail;

$ok = Mail::make()
    ->from('info@example.jp', '事務局')
    ->to('a@example.com', '山田太郎')          // 呼ぶたびに追加。配列も可: ->to(['b@x.jp', 'c@x.jp' => '名前'])
    ->cc('d@example.com')
    ->bcc('log@example.jp')
    ->replyTo('support@example.jp')
    ->subject('{{name}} 様 お申込みありがとうございます')
    ->text($body)
    ->vars(['{{name}}' => '山田'])             // 件名と本文の差し込み
    ->send();                                   // 失敗は false（理由は error() とログ）
```

## 設定

`.env`（環境変数）か `Mail::configure([...])`。`configure()` が優先。

| configure | 環境変数 | 意味 |
|---|---|---|
| `driver` | `MAIL_DRIVER` | `mail`（既定） / `log`（送らずにファイルへ書き出す） |
| `from` / `from_name` | `MAIL_FROM` / `MAIL_FROM_NAME` | `from()` を呼ばないときの差出人 |
| `log_dir` | `MAIL_LOG_DIR` | `log` の出力先。Washi アプリなら既定で `storage/mail` |

## アプリに追加する

`composer.json` の `repositories` に `{ "type": "path", "url": "../washi/packages/mail", "options": { "symlink": true } }`、
`require` に `"washi/mail": "@dev"` を足して `composer update washi/mail`。

## このパッケージがやること

- 件名・名前の UTF-8 エンコードと折り返し、本文の base64（76 文字改行）
- Envelope From（`-f`）を From に揃える
- ヘッダーの改行除去と、全アドレスの検査（1 つでも不正なら送らない。カンマ区切りの文字列は不正扱い）

## やらないこと

- 文面テンプレートの保存・編集画面（テーブルや画面はアプリごとに違うのでアプリ側に置く）
- HTML メール、添付ファイル、SMTP 認証（必要なら PHPMailer などを使う）
- SPF / DKIM / DMARC の設定（DNS とサーバー側の作業）
