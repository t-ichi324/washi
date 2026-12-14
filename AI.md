# AI.md — Washi を初めて見る AI エージェントへ

> **English summary.** Washi (和紙) is a small PHP 8.1+ web framework with zero external dependencies.
> Shape: one front controller (`Washi\App`) → files under `pages/` are the URLs and each `return`s a closure →
> plain-PHP templates under `views/` → an optional DB layer (`washi/db`: query builder + typed `Entity`).
> Whatever a handler returns becomes the response (string → HTML, array/object → JSON, `redirect()` → 302).
> Auth / CSRF / roles are declared as a chain: `page()->auth()->csrf()->then(fn() => ...)`.
> Guiding rule: **the framework owns the HTTP boundary and the dangerous parts (escaping, CSRF, SQL binding,
> session, auth, error pages); the application owns its own organization** — no required folders, base
> classes or config files. Verify any change with `bash tests/smoke.sh`.

---

## 1. Washi とは何か

**「page + view」で Web アプリを書くための PHP フレームワーク**です。

- PHP 8.1 以上、Composer、外部ライブラリ依存なし
- 1 つのフロントコントローラ（`public/index.php`）が全リクエストを受ける
- `pages/` に置いたファイルが URL になる。ファイルは `return fn() => ...` を返すだけ
- `views/` は素の PHP テンプレート。`_layout.php` があれば自動で包まれる
- ハンドラの**戻り値がそのまま応答**になる（文字列は HTML、配列や Entity は JSON）
- 認証・CSRF・ロールは `page()->auth()->csrf()->then(...)` のチェーンで宣言
- DB は任意。未設定なら SQLite（`storage/app.db`）が自動で使われる
- クラス、継承、コントローラ、モデル層、設定ファイルは**一切要求しない**。必要なら使える

### 設計原則（これだけ覚えればよい）

> **フレームワークは「境界」と「危険物」だけを所有し、整理はアプリに任せる。**

境界 = Request を受けて Response を返す場所。危険物 = HTML エスケープ、CSRF、SQL バインド、セッション、認証、エラー画面。
ここは Washi が握る。フォルダ構成、クラス分割、Model の有無は事故に直結しないので Washi は決めない。

設計で迷ったときは次の 2 問が両方 Yes になる案を選ぶ：
1. Hello World は 1 ファイル 10 行以内で書けるか（→ `examples/hello/index.php`）
2. 50 画面のアプリを、フレームワークが何も要求しない状態で読みやすく置けるか（→ `examples/notes/`）

---

## 2. サポートしている機能

| 領域 | できること | 担当 |
|---|---|---|
| ルーティング | `pages/` ファイル解決（最長一致、HTTP メソッド別ファイル `edit.post.php`）、明示ルート `$app->get('/x/{id}', fn)`、`{id:\d+}` 正規表現、405 判定 | `App` |
| ハンドラ | クロージャ引数の自動解決（URL パラメータを名前→位置で束縛、`int`/`float` 検証、`Request` 型注入、`...$rest` で残り全部）。pages の余りセグメントを使い切らなければ 404 | `Handler` |
| ミドルウェア | `fn(Request, Closure $next)` 形式（`$next()` は常に `Response` を返す）。グローバル `$app->use()`、フォルダ単位 `pages/admin/_access.php`、ハンドラ単位 `->use()`、PHP Attribute `#[RequireAuth]` も可 | `Handler`, `App`, `Middleware/*` |
| 組み込みミドルウェア | `->auth()` 未ログインをログイン画面へ、`->guest()`、`->roles('admin')`、`->csrf()`、`->ipAllowlist()` whitelist.txt に無い送信元を 403、`->throttle(5, 900, by: 'user')` 回数超過で 429 + Retry-After | `Middleware/*` |
| リクエスト | GET + POST + JSON body を統合した型付き取得 `str/int/float/bool/arr/all/only`、`validate([...])`、`wantsJson`、`isAjax`、`_method` オーバーライド、信頼プロキシ考慮の `ip()` | `Request` |
| レスポンス | `html/json/redirect/text/file/download/empty`、`->status()->header()->cookie()`。戻り値の自動変換。ステータス行は理由句付きで送る（419 などが Apache で 500 に化けない）。大きなファイルは `file($path, '名前.csv')`（ディスクから少しずつ送る）、作りながら送るなら `stream(fn() => ..., '一覧.csv')`（DB の `chunk()` と組み合わせ、全体をメモリに載せない。書き始めた後の例外はログに残して打ち切り） | `Response`, `App::normalize` |
| ビュー | 素の PHP、`extract` された変数、レイアウト自動包み（既定は `View::layout()` で変更可）、`partial()`、`View::share()`、セクション `View::start()/stop()/section()` | `View` |
| セッション | 遅延開始、HttpOnly/SameSite=Lax/Secure 自動、cookie は basePath 限定、`use_strict_mode`（未知の ID は採用しない）、ログイン・ログアウト・Remember-me 復元時に ID 再生成、opt-in のタイムアウト（`SESSION_IDLE` 無操作 / `SESSION_LIFETIME` ログインから。切れたら中身を捨てて新 ID、`Session::expired()` で判定。Remember-me の cookie があれば自動で再ログインされる）、flash（1 回だけ読める値） | `Session` |
| 認証 | `Auth::login($user)` に任意のオブジェクト/配列、`check/user/id/roles/hasRole`、Remember-me（opt-in、§5 のレシピ。cookie は basePath 限定・HTTPS なら Secure） | `Auth` |
| IP 許可リスト | `whitelist.txt`（1 行 1 件、IP か CIDR、IPv4/IPv6、`#` コメント）。無い・空なら制限なし。ページ/フォルダごと閉じるなら `->ipAllowlist()`、ログイン時だけ弾くなら `ip_allowed()` で判定して `back()` | `IpAllowlist`, `Middleware/RequireIp` |
| 回数制限 | `->throttle($max, $秒, by: '入力名')` は送信元 IP + メソッド + パス（+ 入力値）ごとに全リクエストを数え、超えたら 429。失敗だけ数えるなら `RateLimiter::hit/tooMany/remaining/availableIn/clear` を直接。保存先は `storage/cache/throttle/`（flock、サーバー 1 台向け）、DB などは `RateLimitStore` を実装して `RateLimiter::store()` で差し替え（§5 のレシピ） | `RateLimiter`, `FileRateLimitStore`, `Middleware/Throttle` |
| セキュリティ | CSRF トークン（セッション単位、`csrf_field()`、ヘッダ `X-CSRF-TOKEN` も可）、`password_hash` ラッパ、既定のセキュリティヘッダ、pages のパストラバーサル防止、オープンリダイレクト防止（`redirect()` / `back()` は別ホスト・`//x`・`/\x` を `/` に差し替えて warning ログ。外部へ飛ばすなら `Response::redirect($url)`。判定は `App::isLocalUrl()`）、`orderBy()` は列名を常にクォート（式は `orderByRaw()`） | `Security`, `App` |
| バリデーション | `$r->validate(['email' => 'required\|email'])`（失敗で back() 相当、JSON なら 422）と `Validator::from($r)->rule('email', 'メール')->required()->email()`（チェーン）。判定は共通。ルール: required email url numeric integer date confirmed min max minValue maxValue between regex in + `with(fn)`。日本語文言、`Validator::messages()` で差し替え | `Validator`, `FieldRules`, `ValidationException` |
| フォーム補助 | `back($errors)` でエラーと入力値を flash → `err()` `old()` `has_err()` で再表示 | helpers |
| DB | PDO クエリビルダ（where/join/rel/relMany/page/upsert/chunk など）、型付き `Entity`（find/where/save/delete、dirty tracking、リレーション格納）、`Paginated`、SQL ファイルマイグレーション、SQLite/MySQL/PostgreSQL、ネストトランザクション、クエリ観測フック | `washi/db` |
| アップロード | `$r->file('x')` は `UploadedFile`（選ばれていなければ null）、`$r->files('x')` は `name="x[]"` の複数。`error($maxBytes, ['csv'])` / `imageError($maxBytes, ['jpg', 'png'])` は問題が無ければ null、あれば日本語 1 文（正規のアップロードか・空・大きさ・途中切れ。画像は中身で判定、SVG は不可）。`store($dir, prefix:)` はランダムな名前で保存しファイル名を返す（php・html・svg・js・htaccess などは拒否）。縮小・回転・DB 記録・古いファイルの削除はアプリ（§5 のレシピ） | `UploadedFile`, `Request` |
| エラー処理 | `abort(404)`、`HttpException`、`Db\NotFoundException`→404、`views/_error.{status}.php`→`_error.php`→組み込み画面、`Accept: application/json` なら JSON、デバッグ時はコードプレビュー付き。フォームの POST が `post_max_size` を超えたら（PHP は `$_POST` も `$_FILES` も空にする）ページを動かす前に 413 と上限を返す（CSRF の 419 や「未入力」に化けさせない）。JSON の POST や PUT・PATCH は本体が残るので対象外 | `App`, `Debug` |
| デバッグ | `APP_DEBUG=true` で HTML 応答の末尾にパネルを注入（ページ遷移で、かつ `</body>` を含む完全な HTML 文書のときだけ、最後の `</body>` の直前に。fetch/XHR/htmx の部分ロードや断片には入れない＝`Sec-Fetch-Mode`・`X-Requested-With`・`HX-Request` と文書構造で判定。`Sec-Fetch-*` は HTTPS と localhost にしか送られないため構造でも判定する）。部分ロードの中身はパネルの対象外。要約行（処理時間・メモリ・ステータス・SQL 数）＋タブ: Route（解決したページ/ルート・params・通った `_access.php`・応答ヘッダ）/ Request / Views（描画テンプレートと時間）/ Queries（同一 SQL の繰り返しを ×N 表示＝N+1 の疑い）/ Session。password・token・_csrf・cookie などは `***`。エラー時は要約行を色分けして印を付ける（4xx=⚠️ 橙、5xx=🔴 赤）。例外があれば Error タブ（例外・原因・コード位置・トレース）を先頭に足して選択状態にする。コードはアプリ側の行を出す（`abort()`・`findOrFail` は呼び出し行、該当ページなしの 404 や CSRF・権限の 4xx はコードなしでリクエストを表示。エラー画面も同じ＝`Debug::location()`） | `Debug` |
| 設定 | `.env.defaults`（コミットする既定値）を `.env`（環境ごと）が上書き、実環境変数が最優先 + `new App($root, [...])` の配列。ini などは無い | `Env`, `App` |
| ログ | 日別ファイル（`storage/log/`）または stderr。`Log::exception()` は 1 行を保ったまま ctx JSON にスタックトレースと `previous` 連鎖を記録（深さは `Log::traceLimit()`、0 で無効）。アクセスログは opt-in（`ACCESS_LOG=true`）で `日付-access.log` に 1 リクエスト 1 行（404・405・500 も残る）。書式は `Log::accessFormat(fn(array $e) => '…')` で差し替え。古い日のファイルは `LOG_DAYS` / `ACCESS_LOG_DAYS` で削除 | `Log` |
| メンテナンスモード | `storage/maintenance` を置くと全ページが 503（ファイルの中身があれば画面の文言）。`views/_error.503.php` で画面を変えられる。whitelist.txt に載った送信元だけ通す（一覧が無ければ全員 503） | `App` |
| 状態確認 | `HEALTH_TOKEN`（16 文字以上）を置くと `GET /_health` が JSON を返す（ヘッダ `X-Health-Token`、任意で `HEALTH_IPS`）。直近 24 時間（`?hours=` で 1〜168、または `?since=日時` でその時刻より後。巡回側は前回の `checked_at` を渡せば重ならない）のエラー・警告件数と、同じ種類をまとめた上位 10 件（数字・メール等を伏せた 1 行目と指紋 `fp`）、DB 接続、メンテナンス中か、ログを書き込めるか（`log.writable`。書けなければ error）、時差（`tz`）、アプリが `Health::check()` で足した確認。`status` は ok / warn / error。合わなければ普通の 404。メンテナンス中・ミドルウェアより前に答え、アクセスログに残さない | `Health`, `App`, `Log::parse` |
| CORS | 既定は無効。`CORS_ORIGINS` に挙げたオリジンの JavaScript に、`CORS_PATHS`（既定 `/api`）配下の応答を読ませる。事前確認（OPTIONS）は自動応答。cookie を伴う呼び出しは許可しない | `App` |
| 配置 | サブディレクトリ設置（`basePath` 自動検出）、PHP 組み込みサーバー（`return $app->run();` と書くと public/ の実ファイルはサーバーが静的配信する）、Apache/nginx の index.php フォールバック | `Request`, `App` |

### 提供していないもの（意図的）
テンプレートエンジン（素の PHP で足りる）、DI コンテナ、ORM のリレーション定義 DSL（`rel()/relMany()` の Eager Load のみ）、
キュー、キャッシュ、ファイルストレージ抽象、CLI ツール（未実装）。
メール送信は本体に含めず、必要なアプリだけが任意パッケージ `washi/mail` を足す（§5 のレシピ）。
CSV などのファイル入出力もこのリポジトリには入れない（別リポジトリ `../tsuzuri`）。

---

## 3. アプリの構造（例: examples/notes）

```
myapp/
├── public/index.php        ← 3 行。 $app = new Washi\App(dirname(__DIR__)); $app->run();
├── pages/                  ← URL = ファイル。return で Closure / page()->…->then() / Response / 文字列 / 配列
│   ├── index.php           GET /
│   ├── about.php           GET /about（return せず echo だけでも動く。ページ単位の ->use() は書けない）
│   ├── admin/_access.php   ← 任意。/admin/ 以下の全 URL に掛かるミドルウェア（例: return page()->auth()->roles('admin');）
│   ├── notes/new.php       GET  /notes/new
│   ├── notes/new.post.php  POST /notes/new
│   ├── notes/edit.php      GET  /notes/edit/{id}   ← 余ったセグメントが引数 fn(int $id)
│   └── api/notes.php       GET  /api/notes         ← Paginated を返すと JSON
├── views/                  ← 素の PHP。view('notes/form') = views/notes/form.php。先頭に受け取る変数の `@var`（§5）
│   ├── _layout.php         $content と $title を受ける。`_` 始まりは pages から到達不可
│   ├── _error.php          $status $message $exception を受ける（任意）
│   └── notes/{index,form}.php
├── lib/                    ← 任意。クラス名 = ファイル名で自動ロード。サブフォルダも探す（下の「lib/ の規則」）
│   └── Note.php            class Note extends Washi\Db\Entity { public ?int $id = null; public string $title = ''; }
├── db/migrations/*.sql     ← 名前順に 1 回だけ実行。DB_AUTO_MIGRATE=true か $app->migrate()
├── storage/                ← app.db（既定 SQLite）、log/、cache/（本番の lib/ 対応表）
├── .env.defaults           ← 任意・コミットする既定値（秘密は書かない）
└── .env                    ← 任意・環境ごとの上書き（gitignore）。APP_DEBUG, DB_* など。どちらも無くても動く
```

**必須なのは `public/index.php` だけ。** 他のフォルダは「存在すれば使われる」。名前は `new App($root, ['pages' => 'src/pages'])` のように変更可。

### lib/ の規則（`LibAutoloader`）
```
lib/Models/Shisetsu.php       class Shisetsu             名前空間なし → lib/ 配下をファイル名で再帰的に探す
lib/Services/Mail/Mailer.php  class Mailer               深さも自由
lib/Models/Note.php           namespace App\Models;      名前空間つき → lib/App/Models/Note.php、先頭を剥がした lib/Models/Note.php を先に見て、
lib/Vendor/Acme/Client.php    namespace Acme;               無ければファイル名で探す
```
- **フォルダ名は自由**。役割別（Models / Repositories / Services …）でも機能別でもよい。1 ファイル 1 クラス、ファイル名 = クラス名
- **名前空間なしのクラス名は lib/ 全体で重複させない**。フォルダが違っても同名は置けず、読み込んだ時点で LogicException（黙ってどちらかを読む事故を防ぐ）
- 同名が必要になったら、そのクラスから名前空間を付ける。名前空間つきとなしは同じ lib/ に共存できる
- `.` 始まりのフォルダは探さない。本番（`APP_DEBUG=false`）は対応表を `storage/cache/lib-classmap.php` にキャッシュし、載っていないクラスや消えたパスに当たると 1 リクエスト 1 回だけ作り直す（ファイルを足す・動かすだけなら手作業は不要）。消すなら `$app->clearClassMap()` かファイルを削除。デバッグ時はキャッシュしない

---

## 4. リクエストのライフサイクル

```
public/index.php   $app = new App($root); $app->run();
App::__construct   .env → .env.defaults 読込（先勝ち） → config 配列 → Log/Session/Security/View の configure → lib/ autoload 登録 → DB 接続登録（遅延）
run()              Request::fromGlobals() → handle() → Response::send()
handle()           auto_migrate? → resolve() → Handler::run(グローバル MW → _access.php（外→内） → ページを include → ハンドラ MW → アクション) → セキュリティヘッダ → デバッグパネル
                   チェーンの各段で Response::from() により正規化する（MW の $next() は常に Response）
resolve()          1) 明示ルート（$app->get() 等）  2) pages/ 解決（ファイルを探すだけで include しない）  3) 405 か 404
                   pages/ 配下で 404/405 になる URL も、そのフォルダの _access.php があれば先にそれを通す
例外               HttpException → その status / Db\NotFoundException → 404 / その他 → 500（Log に記録）
                   wantsJson → JSON / views/_error.{status}.php → views/_error.php → Debug::errorPage
```

### pages/ の解決規則（`/a/b/c`、m = get|post|put|patch|delete、HEAD は get 扱い）
最長一致で探す。セグメントは `[A-Za-z0-9_.-]+` のみ、`_` か `.` 始まりは拒否（`_layout` などの私有ファイル保護とトラバーサル防止）。
```
pages/a/b/c.{m}.php → pages/a/b/c.php → pages/a/b/c/index.{m}.php → pages/a/b/c/index.php   params = []
pages/a/b.{m}.php   → pages/a/b.php                                                        params = ["c"]
pages/a.{m}.php     → pages/a.php                                                          params = ["b","c"]
pages/index.{m}.php → pages/index.php                                                      params = ["a","b","c"]
```
- **ディレクトリの `index.php` は URL と完全一致したときだけ**使われ、余りセグメントを受けない。`/admin/kengaku/1` を受けたいなら `pages/admin/kengaku/index.php` ではなく `pages/admin/kengaku.php` に置く
- **余りセグメントはハンドラの引数で使い切らなければ 404**。`/foo/bar` が `pages/index.php`（`fn()`）に落ちても 200 にはならない。echo 型・即値を返すページは引数を持たないので、余りがあれば常に 404（ページのコードは include されるが出力は捨てる）。任意個を受けるなら `fn(string ...$rest)`
ページファイルの `return` の解釈（`App::loadPage`）:

| return したもの | 扱い |
|---|---|
| `Closure` | アクション。`Handler::make($closure)` |
| `Handler`（`page()->auth()->then(fn)`） | そのまま。`then()` 未呼び出しは LogicException |
| `Response` / string / array / object | 即値。ページ単位の MW なしで normalize |
| 何も return しない | include 中の echo 出力を HTML 応答にする（素の PHP モード。ページ単位の MW は無し） |

ページファイルのスコープには `$request`（Request）と `$app`（App）が見える。
ページの include はグローバル MW と `_access.php` を通った後なので、どの形のページでも（echo 型でも、`return` より前の行でも）guard より先には動かない。

### フォルダ単位のミドルウェア（`_access.php`）
`pages/admin/_access.php` は `/admin` と `/admin/...` の全リクエストに掛かる（`.htaccess` 相当）。
- 適用範囲は**解決したファイルの位置ではなく URL** で決める。URL の先頭から `pages/` に実在するディレクトリが続く範囲の `_access.php` を外→内の順に全部掛ける。だから `/admin/xxx` が `pages/index.php` に余りセグメントで落ちても、`pages/admin.php` で解決しても admin の guard は外れない
- 親の guard は子フォルダに累積し、子で解除する方法はない（ログイン画面など公開ページはフォルダの外に置く）
- `return` できるもの: `page()->auth()->roles('admin')`（`then()` を呼んだら LogicException）、`fn(Request, Closure $next)`、その配列、または何も返さない（`View::layout('_layout.admin');` だけ書くなど。この行は guard の判定前、resolve 時に実行される）
- 明示ルート（`$app->get()`）には掛からない
- `$next()` より後の処理は、内側で例外が出ると実行されない。必ず残したいログなどは `try { return $next($r); } finally { ... }`

### アクション引数の解決（`Handler::invoke`）
1. `Request` 型の引数 → 現在のリクエスト
2. 明示ルートの `{name}` と同名の引数 → 名前で束縛
3. それ以外 → 位置順（pages の余りセグメントはここに入る）。可変長引数 `...$rest` は残り全部を受ける
4. `int`/`float` は形式検証し、不正なら 404。`bool` は Cast。デフォルト値と nullable は許容。足りなければ 404
5. pages の余りセグメントが引数に入りきらずに残れば 404（明示ルートの `{name}` は対象外）

### 戻り値の正規化（`App::normalize`）
| 戻り値 | 応答 |
|---|---|
| `Response` | そのまま |
| `null` | 204 |
| string / Stringable | 200 text/html |
| int | 100〜599 ならそのステータスで空ボディ（`return 204;`）。それ以外の数は JSON |
| `Paginated` | JSON `{data, total, page, per_page, last_page}` |
| `toArray()` を持つオブジェクト（Collection 等） | JSON（toArray の結果） |
| array / JsonSerializable（Entity 含む） / その他オブジェクト | JSON |

---

## 5. よくある作業のレシピ

**ページを追加する**
```php
// pages/reports/monthly.php  → GET /reports/monthly/{year}/{month}
return fn(int $year, int $month = 1) => view('reports/monthly', ['title' => "{$year}年{$month}月", 'rows' => Sales::where('ym', "$year-$month")->all()]);
```

**ログイン必須 + POST 保存（バリデーション）**
```php
// pages/items/save.post.php
return page()->auth()->csrf()->then(function (Washi\Request $r) {
    // 失敗したらエラーと入力値を flash して Referer へ戻る（JSON クライアントには 422 {error, errors}）。if は要らない
    $data = $r->validate([
        'name'  => 'required|max:100',
        'price' => 'required|integer|minValue:0',
        'code'  => ['regex:/^(A|B)[0-9]{3}$/', fn($v) => !Item::first('code', $v) ?: ':fieldは使用済みです'],  // | を含むなら配列で
    ], ['name' => '品名', 'price' => '価格', 'code' => 'コード']);
    Item::create($data);                       // ルールを書いたキーのうち送られたものだけ（trim 済み）
    flash('success', '保存しました');
    return redirect('/items');
});
// ビュー: <input name="name" value="<?= old('name', $item->name) ?>"><?= err('name') ?>
```
戻り先を選ぶ・DB を見てからエラーを足すなど手で制御するときはチェーン形式（判定は同じ）:
```php
$v = Washi\Validator::from($r);
$v->rule('email', 'メールアドレス')->required()->email()->max(255);
$v->rule('password', 'パスワード')->required()->min(8)->confirmed();   // password_confirmation と一致
if ($v->validate() && User::first('email', $v->get('email'))) $v->addError('登録済みです', 'email');
if ($v->hasError()) return $v->back('/signup');      // addError($msg) をキー無しで呼ぶと flash('error') になる
```
- `required` と `confirmed` 以外のルール、および `with(fn)` は**値が空なら検査しない**。必須なら `required` を併記する。確認用の一致は `with()` ではなく `confirmed` を使う（空でも検査する）
- 文言は `Validator::messages(['required' => ':fieldは必須です'])` でアプリ全体を差し替え（`public/index.php` で 1 回）、個別には各ルールの最後の引数

**ログイン画面**
```php
// pages/login.php
return page()->guest()->then(fn() => view('login', ['title' => 'ログイン']));
// pages/login.post.php
return page()->guest()->csrf()->then(function (Washi\Request $r) {
    $u = User::first('email', $r->str('email'));
    if (!$u || !Washi\Security::verifyPassword($r->str('password'), $u->password_hash)) return back(['email' => 'メールかパスワードが違います']);
    Washi\Auth::login($u);                 // $u->roles か $u->role があれば ->roles('admin') で使える
    return redirect('/');
});
// pages/logout.post.php
return page()->csrf()->then(function () { Washi\Auth::logout(); return redirect('/login'); });
```
**IP で絞る（管理画面・ログイン）**: 一覧はプロジェクト直下の `whitelist.txt`（public/ の外なので URL からは読めない）。デプロイ対象から外し、環境ごとに置く
```php
// フォルダごと閉じる: pages/admin/_access.php   → 一覧に無い送信元は 403
return page()->ipAllowlist()->auth()->roles('admin');
// ログイン時だけ弾く（画面は誰でも開ける）: pages/login.post.php の先頭で
if (!ip_allowed()) return back(['id' => 'このIP(' . client_ip() . ')ではログインできません。管理者に問い合わせてください。']);
```
ロードバランサ・CDN 越しなら `TRUSTED_PROXIES` にその IP か範囲を書く（`10.0.0.0/8, 192.0.2.5`。未設定だと全員がプロキシの IP に見える。`*` は直接アクセスした人のヘッダも信じて一覧をすり抜けられるので使わない）。
送信元は `X-Forwarded-For` から取る。Cloudflare の下なら `TRUSTED_PROXIES` に Cloudflare が公開している IP 範囲を書き、`PROXY_IP_HEADER=CF-Connecting-IP` を足す（このヘッダは指定したときだけ読む。他のプロキシは利用者が書いた値をそのまま通すため）。

**ログイン試行の回数制限**: 手軽なのは `->throttle()`（成否に関係なく数える）。失敗だけ数えるなら RateLimiter を直接
```php
// pages/login.post.php   15 分に 5 回まで（全リクエストを数える）。超えたら 429（views/_error.429.php で画面を変えられる）
return page()->guest()->csrf()->throttle(5, 900, by: 'user')->then(fn(Washi\Request $r) => ...);

// 失敗だけ数え、ログイン画面にメッセージを出す
$key = 'login:' . mb_strtolower($r->str('user')) . '|' . client_ip();
if (Washi\RateLimiter::tooMany($key, 5)) return back(['user' => '試行回数が多すぎます。' . ceil(Washi\RateLimiter::availableIn($key) / 60) . '分後にお試しください。']);
if (!$u || !password_verify($r->str('password'), $u->password)) { Washi\RateLimiter::hit($key, 900); return back(['user' => 'IDかパスワードが違います。']); }
Washi\RateLimiter::clear($key);
```
キーはアカウント + IP にする（アカウントだけだと他人を締め出せる、IP だけだと共有回線の全員が巻き込まれる）。
複数台構成などで DB に置くなら保存先だけ差し替える（`->throttle()` も同じ保存先を使う）:
```php
// lib/DbRateLimitStore.php   テーブル: rate_limits(k TEXT PRIMARY KEY, hits INT, reset_at INT)
class DbRateLimitStore implements Washi\RateLimitStore
{
    public function increment(string $key, int $decaySeconds): array
    {
        return Washi\Db\Db::transaction(function () use ($key, $decaySeconds) {   // MySQL/PG なら SELECT ... FOR UPDATE で行ロック
            [$n, $at] = $this->peek($key);
            $row = $at ? [$n + 1, $at] : [1, time() + $decaySeconds];
            Washi\Db\Db::table('rate_limits')->upsert(['k' => $key, 'hits' => $row[0], 'reset_at' => $row[1]], ['k']);
            return $row;
        });
    }
    public function peek(string $key): array
    {
        $r = Washi\Db\Db::table('rate_limits')->where('k', $key)->where('reset_at', '>', time())->asRaw()->first();
        return $r ? [(int)$r->hits, (int)$r->reset_at] : [0, 0];
    }
    public function forget(string $key): void { Washi\Db\Db::table('rate_limits')->where('k', $key)->delete(); }
}
// public/index.php（new App の後）:  Washi\RateLimiter::store(new DbRateLimitStore());
// 期限切れ行の掃除は cron などで DELETE FROM rate_limits WHERE reset_at < 現在時刻
```

**ログイン状態を保持する（Remember-me）**: トークンの保存先はアプリが持つ。ハッシュで保存し、cookie の生値と照合する
```php
// public/index.php（new App の後）
Washi\Auth::onLogin(function ($u, ?string $token) {         // login($u, remember: true) のとき $token が来る
    if ($token !== null) Washi\Db\Db::table('users')->where('id', $u->id)->update(['remember_hash' => hash('sha256', $token)]);
});
Washi\Auth::remember(fn(string $token) => User::first('remember_hash', hash('sha256', $token)));  // null なら cookie を消す
// pages/login.post.php:  Washi\Auth::login($u, remember: $r->bool('remember'));
```

**ファイルを受け取る**: `$r->file()` は `UploadedFile`。判定と保存は Washi、縮小・DB への記録・古いファイルの削除はアプリ
```php
// 画像（公開フォルダに置いて <img> で出す）。拡張子は中身から決まり、名前はランダム
$f = $r->file('banner');
if ($f && ($e = $f->imageError(2 << 20)) !== null) return back(['banner' => $e]);   // JPEG・PNG・GIF・WebP、2MB まで
if ($f) $course->banner_file = $f->store(app()->path('public', 'uploads', 'banner'), prefix: "c{$course->id}-");

// 取り込み（保存せず一時ファイルを読む）
$f = $r->file('csv');
if (!$f || ($e = $f->error(5 << 20, ['csv', 'xlsx'])) !== null) return back(['csv' => $e ?? 'ファイルを選んでください。']);
Import::run($f->path);
```
- 拡張子の指定（`error(..., ['csv'])`）は送られた名前で見るだけなので、中身は読み込む側で確かめる
- 文言は `Washi\UploadedFile::messages(['too_large' => ...])` でアプリ全体を差し替え（キー: too_large partial server invalid empty extension image）
- `store()` は失敗すると `RuntimeException`（権限など利用者には直せない理由）。捕まえて `Log::error()` し、画面には一般的な文言を出す
- 送信全体が `post_max_size` を超えたときは、ページに届く前に 413 になる（§2 エラー処理）

**JSON API**
```php
// pages/api/items.php            GET  /api/items?page=2  → Paginated envelope
return fn(Washi\Request $r) => Item::query()->orderBy('id', 'desc')->page($r->int('page', 1), 20);
// pages/api/items.post.php       POST /api/items  (JSON body OK)
return fn(Washi\Request $r) => json(Item::find(Item::create($r->only(['name']))), 201);
```
API クライアントには `Accept: application/json` を付けさせると、エラーも JSON で返る。CSRF はセッション Cookie を使わない API なら不要。

**独自ミドルウェア**
```php
// lib/RequireCan.php
#[\Attribute(\Attribute::TARGET_FUNCTION)]
class RequireCan implements Washi\Middleware\Middleware {
    public function __construct(private string $perm) {}
    public function __invoke(Washi\Request $r, Closure $next): mixed {
        if (!can($this->perm)) abort(403);
        return $next($r);
    }
}
// 使う側: return page()->auth()->use(new RequireCan('items.edit'))->then(fn() => ...);
// または:  return #[RequireCan('items.edit')] fn() => ...;   （Attribute は Handler が自動収集）
// 全ページ共通: $app->use(fn($r, $next) => ... ) を public/index.php で
```

**フォルダごと保護する（管理画面など）**
```php
// pages/admin/_access.php   → /admin 以下の全ページ（と未知の URL）に掛かる。各ページには何も書かなくてよい
Washi\View::layout('_layout.admin');                       // admin 配下の既定レイアウト（任意）
return page()->auth()->roles('admin')->csrf()
    ->use(function (Washi\Request $r, Closure $next) {      // 後処理: $next() は常に Response
        Washi\Log::info('admin', ['user' => Washi\Auth::id(), 'path' => $r->path]);
        return $next($r)->header('X-Robots-Tag', 'noindex');
    });
```

**Entity を定義する（これが「モデル」のすべて）**
```php
// lib/Item.php
class Item extends Washi\Db\Entity {
    protected static ?string $table = 'items';     // 省略時は snake_case(クラス名)+'s'
    public ?int $id = null; public string $name = ''; public int $price = 0; public ?string $created_at = null;
    protected static function defaultScope(Washi\Db\Query $q): void { $q->where('items.deleted_at', null); } // 任意
}
Item::find(1); Item::findOrFail(1); Item::where('price', '>', 100)->orderBy('price')->all();
Item::query()->orderBy($r->str('sort'))->all();  // 列名は常にクォート。空白・括弧入りは例外。式は ->orderByRaw('RANDOM()')（入力を混ぜない）
$i = new Item(['name' => 'a']); $i->save();  $i->price = 5; $i->save();  $i->delete();
Item::query()->rel(Category::class)->all();   // N:1 Eager Load → $item->rel(Category::class)?->name
Washi\Db\Db::table('logs')->insert([...]);    // Entity を作らず素のテーブル操作
Washi\Db\Db::transaction(fn() => ...);
```
テーブルの列は型付きプロパティで宣言する（エディタ補完と実行時の型検査が両方効く）。Laravel のように列をクラスコメントの `@property` に移して `__get` で読む形にはしない（型検査が消え、`toArray()` や変更検知がコメントの解析頼みになる）。
`save()` が INSERT / UPDATE するのも宣言済みプロパティだけ。JOIN・集計の列や打ち間違い（`$i->nmae = ...`）は `toArray()` / JSON には出るが保存されない。
`@property-read` を書くのは、JOIN・集計で増える列など宣言していないプロパティ（`__get` で読まれるもの）だけ:
```php
/**
 * search() の JOIN で入る列
 * @property-read string|null $kunren_name
 */
class Meibo extends Washi\Db\Entity { public ?int $id = null; /* ... */ }
```

**view が受け取る変数は先頭に `@var` で書く**（約束事）: `view()` は配列を `extract()` で変数にするので、書かないとエディタ（Intelephense など）が未定義変数として警告し、補完も効かない。1 変数 1 行。実行時には何もしない
```php
<?php
/** @var string                       $title */
/** @var \Washi\Collection<int, Note> $notes */   // Collection は @template 付きなので foreach の $note が Note 型になる
?>
```
ページ側で渡す変数と食い違ってもエディタは気づけないので、渡す配列を変えたら view の `@var` も直す。

**レイアウトとセクション**
```php
// views/_layout.php
<title><?= h($title ?? 'App') ?></title> ... <main><?= $content ?></main> <?= Washi\View::section('scripts') ?>
// views/some.php
<?php Washi\View::start('scripts'); ?><script>...</script><?php Washi\View::stop(); ?>
// レイアウトを変える: view('x', $data, layout: '_layout.admin')   無し: layout: false   既定を変える: View::layout('_layout.admin')
```

**マイグレーション**: `db/migrations/002_add_price.sql` を置く → `.env` に `DB_AUTO_MIGRATE=true` か `php -r '(new Washi\App(__DIR__))->migrate();'`。

**メールや QR コードに載せる URL**: `abs_url('/reserve/confirm', ['t' => $token])` は `https://host/...` を返す。`.env` に `APP_URL=https://example.jp/app`（basePath まで）を書くとそれを起点にする。未設定だとリクエストの Host ヘッダから作るが、Host は送信側が書き換えられるので本番では必ず設定する。

**メールを送る**（任意パッケージ `washi/mail`。追加方法と設定は [packages/mail/README.md](packages/mail/README.md)）
```php
$ok = Washi\Mail\Mail::make()->from('info@example.jp', '事務局')->to($email)->cc($staff)->subject($subject)->text($body)->send();
```
失敗は false（理由はログ）。開発では `.env` に `MAIL_DRIVER=log`（送らずに `storage/mail/` へ書き出す）。文面テンプレートの保存と編集画面はアプリが持つ。`mail()` を直接呼ばない。

**メンテナンスモード**: 作業前に `storage/maintenance` を作り、終わったら消す（`echo "10時まで作業中です" > storage/maintenance`。空でもよい）。作業者は whitelist.txt に IP を書いておく。PHP が動いて初めて効くので、`vendor/` の差し替え中はエラーになりうる。配置用の zip に手元の `storage/maintenance` を入れない。

**別ドメインから API を呼ばせる（CORS）**: `.env` に `CORS_ORIGINS=https://www.example.jp`。対象は `/api` 配下だけ。`*` にすると、IP 許可リストだけで守っているページが対象パスにある場合、許可された回線の利用者が開いた他サイトから読めてしまう。ログインが要る API を別ドメインから呼ぶ用途には使えない（cookie を許可しないため）。

**本番配置**: DocumentRoot を `public/` に。Apache は `.htaccess` で `FallbackResource /index.php`、nginx は `try_files $uri /index.php?$query_string`。サブディレクトリでも `url()` がプレフィックスを付ける。`APP_DEBUG=false`、`LOG_TARGET=stderr`（コンテナ）。

---

## 6. ヘルパー一覧（`packages/washi/inc/helpers.php`、全て `function_exists` ガード付き）

| 関数 | 返り値 | 用途 |
|---|---|---|
| `page(?callable)` | `Handler` | `return page()->auth()->csrf()->then(fn() => ...)` |
| `view($tpl, $data=[], $layout=null)` | `Response` | `views/$tpl.php` をレイアウトで包んで HTML |
| `render($tpl, $data)` | string | レイアウトなしの文字列 |
| `partial($tpl, $data)` | void | テンプレート内で別テンプレートを echo |
| `title($t)` | string | レイアウトの `$title` を設定 |
| `redirect($to, 302)` | `Response` | `url()` を通す。外部 URL は `/` に差し替え（`redirect($r->str('next'))` が安全）。意図して外部へ飛ばすなら `Response::redirect($url)` |
| `back($errors=[], $withInput=true, to: null)` | `Response` | Referer へ（別ホストの Referer なら `/`）。`_errors` `_old` を flash。`to: '/items/edit/1'` で戻り先を指定（扱いは `redirect()` と同じ） |
| `json($data, 200)` | `Response` | |
| `abort($status, $msg='')` | never | `HttpException` |
| `request()` / `input($k, $d=null)` | | 現在の Request / 統合入力 |
| `user()` | object\|array\|null | `Auth::user()` |
| `flash($type, $text)` / `flashes()` | | 次のリクエストで 1 回だけ表示するメッセージ |
| `old($k, $d='')` / `err($k)` / `has_err($k)` | string | フォーム再表示（エスケープ済み）。`old('note', $row->note)` のように `$d` は null・数値もそのまま渡せる |
| `csrf_field()` / `csrf_token()` | string | `<input type=hidden name=_token>` |
| `url($path, $query=[])` | string | サブディレクトリのプレフィックス付与。絶対 URL は素通し |
| `abs_url($path, $query=[])` | string | スキーム + ホスト付き（`APP_URL` 優先）。メール本文・QR など外に出す URL 用 |
| `asset($path)` | string | 公開ディレクトリのファイルの URL。更新時刻を `?v=` に付ける（キャッシュ対策）。CSS・JS・画像は `url()` ではなくこれ |
| `h($v)` | string | HTML エスケープ（ENT_QUOTES, UTF-8） |
| `js($v)` | string | `<script>` 内に値を書く（`const rows = <?= js($rows) ?>;`）。`< > & ' "` を `\u` 形式にして `</script>` で閉じさせない。素の `json_encode()` は閉じる。属性値には `h(js($v))` |
| `checked/selected/disabled($bool)` / `options($list, $sel)` | string | HTML 属性の出力 |
| `env($k, $d)` / `app()` | | |
| `client_ip()` / `ip_allowed($ip=null)` | string / bool | 送信元 IP（`trusted_proxies` 考慮）/ whitelist.txt に載っているか（一覧が空なら true） |
| `dump(...)` / `dd(...)` | | デバッグ |

---

## 7. 設定（`new App($root, $config)` と環境変数）

| config キー | 既定 | 環境変数 | 意味 |
|---|---|---|---|
| `debug` | false | `APP_DEBUG` | 例外詳細・デバッグパネル・E_ALL |
| `debug_panel` | true | | debug 時に HTML 末尾へパネル注入 |
| `timezone` | Asia/Tokyo | `APP_TIMEZONE` | |
| `pages` `views` `lib` `storage` | 同名 | | ディレクトリ名（root 相対か絶対） |
| `migrations` | db/migrations | | |
| `auto_migrate` | false | `DB_AUTO_MIGRATE` | 毎リクエスト先頭で未実行 SQL を流す（開発用） |
| `layout` | _layout | | `view()` の既定レイアウト |
| `login_page` | /login | `APP_LOGIN_PAGE` | `->auth()` の遷移先 |
| `session_name` | washi_sid | `SESSION_NAME` | |
| `session_idle` | 0 | `SESSION_IDLE` | 秒。無操作がこれを超えたらセッションを破棄（ログアウト扱い）。0 で無効 |
| `session_lifetime` | 0 | `SESSION_LIFETIME` | 秒。ログイン（ID 再生成）からこれを超えたら操作中でも破棄。0 で無効 |
| `csrf_token` | _token | | フィールド名。環境で変わらない値なので配列に書いてよい（既存フォームの hidden 名に合わせるなど） |
| `log` | storage | `LOG_TARGET` | `storage` → storage/log/日付.log、`stderr`、または絶対パス |
| `log_days` / `access_log_days` | 0 | `LOG_DAYS` / `ACCESS_LOG_DAYS` | `日付.log` / `日付-access.log` を残す日数。それより古いファイルは、その日の最初の書き込み時に消す。0 は消さない。stderr には無関係 |
| `access_log` | false | `ACCESS_LOG` | true で `App::run()` が応答確定後に 1 行書く（`日付-access.log`、`log` と同じ出力先。stderr なら stderr）。ミドルウェアではなく `run()` が書くので、ルートに当たらない 404/405 や例外の 500 も記録される。`handle()` を直接呼ぶテストでは書かない |
| `access_ignore` | '' | `ACCESS_LOG_IGNORE` | カンマ区切り。URI にその文字列を含むリクエストは記録しない（ログ閲覧画面・死活監視など） |
| `health_token` | '' | `HEALTH_TOKEN` | 16 文字以上で `GET /_health` を有効化。呼ぶ側はヘッダ `X-Health-Token` で送る（さくら等の CGI は `Authorization` を PHP に渡さないため独自ヘッダ）。空・短いなら無効 |
| `health_ips` | '' | `HEALTH_IPS` | `/_health` を呼べる IP / CIDR（カンマ区切り）。空なら IP では絞らない |
| `health_token_query` | false | `HEALTH_TOKEN_QUERY` | true で `/_health?token=…` も受ける（ブラウザで開く用。ヘッダがあればヘッダ優先）。URL は Apache のログや履歴に残るので `health_ips` と組み合わせる。Washi のアクセスログでは `token=***` に伏せる |
| `url` | '' | `APP_URL` | `abs_url()` の起点（`https://example.jp/app`）。空ならリクエストの Host から |
| `trusted_proxies` | '' | `TRUSTED_PROXIES` | 送信元を示すヘッダ（X-Forwarded-For）を信じる中継役の IP / CIDR（カンマ区切り、`*` 可） |
| `proxy_ip_header` | '' | `PROXY_IP_HEADER` | 中継役が必ず上書きする送信元ヘッダ名（`CF-Connecting-IP`、`X-Real-IP` など）。指定時はこれを優先。`trusted_proxies` に当たる相手のときだけ読む |
| `cors_origins` | '' | `CORS_ORIGINS` | 別ドメインの JavaScript に許可するオリジン（`https://www.example.jp`、カンマ区切り）。`*` は誰でも。空なら無効 |
| `cors_paths` | /api | `CORS_PATHS` | CORS を適用するパス（配下を含む、カンマ区切り） |
| `ip_allowlist` | whitelist.txt | `IP_ALLOWLIST` | `->ipAllowlist()` / `ip_allowed()` の一覧（root 相対か絶対）。無い・空なら制限なし |
| `security_headers` | true | | X-Frame-Options / nosniff / Referrer-Policy |

`Log::traceLimit(int $frames)` で例外ログのスタックフレーム数を変更できる（既定 20、0 でトレース無しの 1 行に戻る）。

**アクセスログの書式**: 既定は `時刻 ⇥ ステータス ⇥ 処理時間 ⇥ IP ⇥ ユーザー(未ログインは -) ⇥ メソッド ⇥ URI`（タブ区切り）。変えるなら `new App()` の後で一度だけ（UA・絵文字・セッション短縮ハッシュなどはアプリ側で足す。FW は UA の解析を持たない）:
```php
Washi\Log::accessFormat(fn(array $e) => implode("\t", [$e['time'], $e['status'], $e['ms'] . 'ms', $e['ip'], $e['sid'] ?? '-', $e['user'] ?? '---', $e['method'], $e['uri'], $e['ua']]));
```
`$e` のキー: `time status ms ip user sid method uri ua referer`。`user` は `Auth::id()`（ログイン済みのときだけ）、`sid` はセッション ID の短縮ハッシュ（セッションが始まっていなければ null）。アクセスログのためにセッションを新たに開始することはない。`ms` は App 生成から応答確定まで（送信時間は含まない）。書式が例外を投げてもリクエストは壊れず、エラーログに残して既定の書式で書く。最低ログレベルの影響は受けない。

**優先順位**（Env::load は既にあるキーを上書きしない＝先勝ち）:
`実環境変数 > new App() 前に Env::load() したファイル > .env > .env.defaults > コード内の既定値`。
`new App($root, [...])` の配列はこれら全部より強い。**環境で変わる値は配列に書かない**（本番の `APP_DEBUG=false` が効かなくなる）。
`.env.defaults` には本番で安全な値を書き、開発機の `.env` で `APP_DEBUG=true` などにする。`.env` に `KEY=`（空）と書けば既定値を空で上書きできる。

DB 環境変数: `DB_DRIVER`（sqlite / mysql / pgsql。未設定なら SQLite `storage/app.db`）、`DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_CHARSET DB_TIMEZONE DB_SQL_MODE DB_SCHEMA DB_SQLITE_PATH DB_SOCKET`、`DB_LOG=true` で全クエリを Log へ。
コードからは `Washi\Db\Db::addConnection('default', Washi\Db\Connection::sqlite($path))` などで上書き可（`new App()` の前に呼ぶ）。

---

## 8. リポジトリ地図（開発者・エージェント向け）

```
washi/
├── AI.md  CLAUDE.md  README.md
├── composer.json            開発用 monorepo。path repository で packages/* を symlink。利用者は各パッケージを require する
├── packages/
│   ├── support/  washi/support   Washi\Collection（配列ラッパ）, Washi\Cast（安全な型変換）          依存なし
│   ├── db/       washi/db        Washi\Db\{Db, Connection, Query, Entity, Paginated, Migration, NotFoundException}   support のみ
│   ├── washi/    washi/washi     Washi\{App, Handler, Request, Response, View, Session, Auth, Security, Env, Log, Health, Debug, HttpException,
│   │                                   Validator, FieldRules, ValidationException, LibAutoloader, IpAllowlist}
│   │                             Washi\Middleware\{Middleware, RequireAuth, RequireGuest, RequireRole, RequireIp, VerifyCsrf}   inc/helpers.php
│   └── mail/     washi/mail      Washi\Mail\Mail（任意。本体は依存しない）                               依存なし
├── examples/hello/index.php     1 ファイル版（明示ルートのみ、DB 自動 SQLite）
├── examples/notes/              pages + views + lib/Note.php + db/migrations の CRUD
├── tests/smoke.sh               両サンプルを PHP 組み込みサーバーで起動し curl で検証（末尾で query_groups.php も実行）
├── tests/query_groups.php       where(fn) のグループ条件（プレースホルダ衝突・入れ子）を Query 直叩きで検証
├── tests/request_basepath.php   サブディレクトリ設置（+ public/ への内部転送）時のパス解決
├── tests/env_layers.php         .env.defaults / .env / 実環境変数 / 先行 Env::load の優先順位
├── tests/debug_panel.php        デバッグパネルの注入条件（完全な文書のみ・部分ロード除外）と明示ルートの記録
├── tests/validator.php          バリデータ（両方の入口・各ルール・422/back）、old() の既定値、abs_url()
├── tests/lib_autoload.php       lib/ の自動読み込み（サブフォルダ・名前空間なし/つき・重複・本番キャッシュ）
├── tests/maintenance_cors.php   メンテナンスモード（503・通す IP）と CORS（許可オリジン・事前確認・エラー応答）
├── tests/health.php             GET /_health（認証・集計・伏せ字・DB・メンテナンス中・Health::check）と Log::write → parse の往復
├── tests/mail.php               washi/mail（mail() に渡るヘッダー・本文、log ドライバ、不正な宛先の拒否）
└── tests/ip_allowlist.php       whitelist.txt の照合（IP・CIDR・IPv6・コメント・空なら制限なし）
```

### 依存の向き（守ること）
`support ← db ← washi`。`washi/db` から `Washi\App` `Washi\Request` などを参照してはいけない。
DB 層がログやトレースを必要とする場合は `Db::listen(fn($sql, $params, $sec, $connKey, $kind))` に外から注入する。

### 各ファイルの責務（HTTP 層）
| ファイル | 責務 |
|---|---|
| `App.php` | 起動、設定、ルート登録 API、pages 解決、`normalize()`、例外→応答、デバッグパネル、`App::current()` |
| `Handler.php` | ミドルウェアチェーン + アクション。引数解決。`->auth()/guest()/roles()/csrf()/use()/then()` |
| `Request.php` / `Response.php` | 値オブジェクト。`Request::fromGlobals()` / `Response::send()` だけが SAPI に触る |
| `View.php` | テンプレート include とレイアウト。`ob_start` で捕捉、例外時にバッファを片付ける |
| `Session.php` | `$_SESSION` の遅延開始と flash（`_flash` キー配下、1 リクエスト後に消える） |
| `Auth.php` / `Security.php` | セッションキー `_auth` / `_csrf` |
| `Debug.php` | 組み込みエラー HTML（コードプレビュー）とパネル。アプリの views には依存しない。パネルの材料は `Debug::record($kind, $row)` で App/View から積む（debug + debug_panel 時以外は何もしない）。タブは CSS のみ（JS なし、アプリの CSP で壊れない） |
| `LibAutoloader.php` | lib/ の自動読み込み（App が登録）。名前空間つきはパス、それ以外はファイル名の対応表で探す。本番は storage/cache にキャッシュ |
| `IpAllowlist.php` | whitelist.txt の読み込みと IP/CIDR 照合（`IpAllowlist::matches` が唯一の判定箇所）。`RequireIp` と `ip_allowed()` はここを呼ぶだけ |
| `Validator.php` / `FieldRules.php` | 入力・エラー・back() を持つ Validator と、1 フィールドのルールと判定（FieldRules::check が唯一の判定箇所）。`ValidationException` は App が back() / 422 に変える |
| `RateLimiter.php` `RateLimitStore.php` `FileRateLimitStore.php` | 回数制限。判定は RateLimiter、保存は RateLimitStore（既定はファイル + flock）。`Middleware/Throttle` は RateLimiter を呼ぶだけ |
| `UploadedFile.php` | 送られた 1 ファイル。判定（`check()` が唯一の判定箇所）と保存。`$_FILES` の形を知っているのはここと `Request::file()/files()` だけ |
| `Health.php` | `/_health` の中身（ログ集計・DB・`Health::check()` の実行・status の判定）。認証と 404 は App（`healthResponse`）。ログは `Log::parse()` で読み、自前で書式を持たない |
| `Middleware/*` | それぞれ 1 クラス 1 責務。`#[\Attribute]` 付きなので closure に付けられる |

---

## 9. 未実装・次の候補（優先順）

1. **CLI `bin/washi`**: `serve`、`make:page`、`make:entity`（DB スキーマから Entity 生成）、`migrate`
2. **`Entity::sync()`**: 型付きプロパティから SQLite の CREATE TABLE を生成（試作用）
3. **`RequireRole` の判定フック**: ロール文字列以外の権限モデル（`can()` 相当）を差し込めるようにする
4. **Packagist 公開**: `washi/support` `washi/db` `washi/washi`（ベンダー名は 2026-09 時点で空き）
5. Cookie API の整理

---

## 10. 作業ルール

1. 変更したら **`bash tests/smoke.sh`**（`failed: 0` を確認）。新しい挙動には check を 1 行足す
2. 「要求」を増やす変更（必須フォルダ、必須基底クラス、必須設定）は原則しない。まず helpers か `Handler` のメソッドで「提供」できないか考える
3. 依存の向きを守る（§8）。`washi/db` に HTTP 層の参照を入れない
4. 新しいファイルは先頭 docblock に「何をするか・どう使うか」を書く（全ファイルがそうなっている）
5. 日本語コメント可、識別子は英語
6. 設計判断を変えるときは §11 の表の「理由」も書き換える

---

## 11. 設計判断の記録（読み飛ばしてよい）

| 判断 | 理由 |
|---|---|
| Model 層を廃止し `Entity` を「型付きの 1 行」という部品としてだけ残す | Web MVC の M は曖昧で、Model/Bag/Store/Entity のように役割が分裂しやすい。層として要求する価値がない |
| `pages/` のファイル = URL、`return fn() => ...` | クラス名・メソッド名・ルート登録の三重記述をなくし、素の PHP の手軽さに戻す |
| フロントコントローラは残す（純粋な file=URL にしない） | 認証・CSRF・エラー処理を全ファイル先頭に書く世界に戻らないため。ミドルウェアをここで通す |
| 戻り値規約 | `Response::view()` のような包む作業を消し、1 行ハンドラを可能にする |
| ミドルウェアは `fn(Request, Closure $next)`、Attribute 記法も可 | Attribute をフレームワーク側の if 文で列挙する方式だと、アプリが独自のものを追加できない |
| フォルダ単位 MW は `pages/**/_access.php`（`.` 始まりにしない） | 認証を全ページに書くと 1 枚の書き忘れが穴になる。`.access.php` は ls・グロブ・FTP・デプロイで落ちやすく、消えると黙って全公開になる（fail-open）。`_` は既に「フレームワークが認識し URL から届かない」の印。名前は `.htaccess` の連想で access |
| `_access.php` はページを include する前に走らせ、適用範囲は URL で決める | 以前は resolve 時に include していたため、echo 型ページや `return` 前の行は MW より先に実行されていた。ファイル位置で決めると `/admin/xxx` が `pages/index.php` のフォールバックに落ちたとき guard が外れる。検証は smoke.sh の `_access:` |
| MW チェーンの各段を `Response::from()` で正規化 | 後処理 MW がヘッダを足すたびに normalize を書かずに済むように。`App::normalize()` は互換のため残し `Response::from()` に委譲 |
| 設定は `.env` + `new App()` の配列のみ | 設定ファイルの種類を 1 つに |
| 既定値は `.env.defaults`（固定名・自動読込）、`.env` が上書き。`.env` + `.env.local` 方式にはしない | 書式は同じなので「設定ファイルの種類」は増えない。既に gitignore 済みで秘密入りの `.env` の意味を変えると、コミット事故を招く。ファイル名やパスは設定させない（どのアプリでも同じ場所を見ればよい、優先順位を取り違えない、public/ に置かれない）。別ファイルが要るときは `new App()` の前に `Env::load()` を呼ぶ（先勝ちなので最優先になる） |
| `Env::set()` は作らない | env は外から渡る入力で、起動時に 1 回読むもの。実行中に書き換えると、既に config 配列を組んだ後の App には効かないなど、呼ぶ位置で結果が変わる。コードで決める値は `env('KEY', '既定')` か `new App()` の配列に書く |
| DB 未設定なら SQLite 自動 | 「サクっと」の核。DB 設計を後回しにできる |
| `washi/db` は HTTP 層に依存しない | 単体ライブラリとして他プロジェクトにも `require` できる状態を保つ |
| 静的ファサードは `Auth` `Session` `Security` `View` `Log` `Db` に限定し、`Request`/`Response` はインスタンス | ミドルウェアが Request を受け Response を返す形にするため。`request()` ヘルパーで手軽さは維持 |
| 名前 Washi | 「薄くて軽いのに強い」紙。page = 1 枚の紙。Packagist の `washi/*` が空いていた |
| `basePath` は SCRIPT_NAME 由来だが、剥がせないときは末尾 1 階層を落として再試行する | `.htaccess` で `public/` へ内部転送すると SCRIPT_NAME は `/app/public/index.php`、URL は `/app/...` になり、prefix が一致せず path を剥がせない。結果 basePath が `/app/public` のままになり、全 URL が index に落ちて 404 が出せなくなる。検証は `tests/request_basepath.php` |
| `App::run()` は `bool` を返し、フロントコントローラは `return $app->run();` と書く | `php -S ... public/index.php` ではルータスクリプトが css・画像まで受け取ってしまい 404 になる。実ファイルなら false を返して組み込みサーバーに配信させる（PHP ファイルは除外し、ソースを晒さない）。戻り値を無視する既存の `$app->run();` もそのまま動く |
| プレースホルダ名は `count($params)` ではなく単調増加カウンタ `$phSeq`（`where(fn)` の子 Query と参照共有） | `count()` だと子 Query が空の `$params` から採番し直すため、`where('a',1)->where(fn($q) => $q->where('b',2))` で `:w0` が衝突して外側の束縛が上書きされていた（静かに誤った結果を返す）。グループは `compileConditions()` で再帰的に組む（以前は 1 段しか展開できず、入れ子は壊れた SQL になった）。検証は `tests/query_groups.php` |
| pages の余りセグメントは引数で使い切らなければ 404（設定で切り替えない） | 以前は捨てていたため、存在しない `/foo/bar` が `pages/index.php` で 200 になり、全アプリが `if (request()->segments()) abort(404);` を書いていた（既存アプリの移植で判明）。引数を宣言する = その URL を受けると宣言している、という規則にすれば設定は要らない。任意個は `...$rest`。明示ルートの `{name}` はパターンに書いた時点で受けると宣言しているので対象外。検証は smoke.sh の `extra segment` 他 |
| ステータス行は `header("HTTP/1.1 419 Page Expired")` と理由句付きで送る | `http_response_code()` は番号しか渡さず、Apache(mod_php) は自分の表に無い 419 を 500 に置き換える（画面は 419 なのにログと監視は 500）。CSRF を 403 に変えるのではなく送り方を直した。組み込みサーバーも `419 Unknown Status Code` だった |
| バリデータの入口は `$r->validate()`（宣言・例外）と `Validator::from()`（チェーン）の 2 つ、判定は `FieldRules::check` 1 か所 | 宣言は 1 行で済み if も要らない。チェーンは戻り先の指定や DB を見てからのエラー追加など、手で制御したい画面用。2 つの判定を持つと挙動がずれるので中身は共通 |
| `with(fn)` と `required` / `confirmed` 以外のルールは、値が空なら検査しない | 任意項目に「入力されたら形式を検査」を書けるようにするため（Laravel の implicit rule と同じ）。代わりに確認用フィールドの一致は `with()` で書くと空同士で素通りするので、専用の `confirmed` を用意し空でも検査する |
| lib/ はサブフォルダも探し、名前空間なしのクラスはファイル名で引く。同名は例外 | lib/ が 30 クラスを超えると役割別に分けたくなるが、そのためだけに名前空間を付けると pages/・views/ の全ファイルに use が要る（移植したアプリで約 150 ファイル）。フォルダ構成を要求しない方針どおり、分け方はアプリに任せる。同名を先勝ちで読むと、フォルダを足しただけで別のクラスが静かに読まれるので重複は例外にする。対応表は本番だけキャッシュし、ミスや消えたパスで自動的に作り直す（デプロイ手順にキャッシュ削除を増やさない）。検証は `tests/lib_autoload.php` |
| IP 許可リストは無い・空なら制限なし（fail-open）。ミドルウェアは 403 だけ、ログイン時に弾くのは `ip_allowed()` でアプリが書く | `_access.php` を `.` 始まりにしなかったのは消えると黙って全公開になるからだが、許可リストは逆で、fail-closed だと一覧を置く前の初回デプロイや書き損じで全員が締め出され、サーバーに入れない限り直せない。一覧は環境ごとの値でデプロイから外すので「コードだけ先に入れ、許可が出たら一覧を置く」運用にもなる。書式は PHP 5 系の旧システム（既存システムの `common/ipguard.php`）と同じにして、運用を揃える。弾き方（403 か、ログイン画面にメッセージ）は画面ごとに違うので、FW は判定と 403 だけを持つ。検証は `tests/ip_allowlist.php` と smoke.sh の `ip:` |
| 回数制限の保存先は既定でファイル、DB などは `RateLimitStore` を実装して差し替え（FW は DB に依存しない） | DB を既定にするとテーブル作成（マイグレーション）が前提になり、`->throttle()` を 1 行足すだけでは動かない。ファイルなら設定ゼロで動く。既存アプリはどれもサーバー 1 台で、セッションも PHP 標準のファイルのままにしたのと同じ割り切り。差し替え口（3 メソッド）だけ用意して、`->throttle()` と 429 応答は保存先に関係なく使えるようにした。ミドルウェアはハンドラの前に動くので成否を知らず、全リクエストを数える。失敗だけ数えるのは RateLimiter を直接呼ぶ。429 の Retry-After を付けるため `HttpException` に任意のヘッダを持たせた。検証は `tests/rate_limiter.php`（flock の取りこぼしを 8 プロセス並列で確認）と smoke.sh の `throttle:` |
| 状態確認は FW 組み込みの `/_health`（トークン + 任意の IP、合わなければ 404）。ログは `Log::parse()` で読み、読めない行は warn。警告ログでは status を変えない | 複数アプリのエラーログを毎日ログインして見る手間を、1 か所からの巡回で減らすため。各アプリにページを書かせると形がそろわないので FW が持つ（`.env` 1 行で有効、既定は無効）。pages は `_` 始まりを拒否するのでアプリの URL と衝突しない。メンテナンス中・ミドルウェアより前に答えるのは、ログインや DB の状態に左右されずに状態を返すため。トークンは `Authorization` ではなく `X-Health-Token`（さくらの CGI は Authorization を落とす）。URL に載せると Apache のログ・履歴に残るので既定は受けず、ブラウザで見たいときだけ `HEALTH_TOKEN_QUERY=true` で opt-in（Washi 側のアクセスログでは伏せる）。書式の読み取りを `Log` の `write()` の隣に置き、往復をテストする。それでも読めなくなったら「0 件で正常」と黙らず `unparsed` で warn にする。ログのフォルダに書き込めない（権限・容量）ときも、エラーが残らず 0 件に見えるので `log.writable: false` で error にする。`tz` は巡回側が自分と時差が違うと気付けるように返す（`since` や時刻はタイムゾーン無しの文字列のため）。そのために `write()` はメッセージの改行を `\n` にして 1 エントリ 1 行を保証した。403 / 404 などの警告は日常的に出るので件数だけ返し、判断は集約側（`fp` で初出を見る）に任せる。メッセージは数字・メール等を伏せ、ctx は返さない。SQLite のファイルが無いアプリで DB を確かめるとファイルが作られるので none にする。検証は `tests/health.php` と smoke.sh の `health:` |
| アップロードの判定と保存は本体の `UploadedFile`（`$r->file()` の戻り）。縮小・回転・DB 記録はアプリ。互換のための配列アクセスは持たない | 2 つのアプリ（reserv のバナー、salon-flyer の写真）が同じ確認（正規のアップロードか・大きさ・中身の形式・ランダムな名前）を自前で書いており、kunrenshien は「大きすぎる」を「選んでください」と表示していた。危険物（公開フォルダへの .php 保存、拡張子での画像判定）なので本体に置く。Packagist 公開前で利用者が手元の 3 アプリだけのため、入口を 2 つにせず戻り値を変えてアプリ側を直した |
