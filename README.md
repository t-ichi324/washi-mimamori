# washi-mimamori

Washi で作ったアプリの `GET /_health` を 1 か所から見守る、小さな監視サイト。フレームワークなし（素の PHP 8.1+、curl・pdo_sqlite・mbstring）。

- 画面（閲覧のみ）: 開くと全サイトの状態を確認して一覧にする。件数は直近 24 時間（`screen_hours` で変更可）。サイトごとの詳細・直近 7 日の記録・確認の履歴
- 定期確認（cron）: エラーはメール（同じ種類は 1 日 1 通）、警告は記録だけ（その日の合計が N 件以上で 1 日 1 通）、
  応答なしが続いたらメール・復旧したら 1 通、毎日 1 回まとめを送る（届かなければ監視が止まっている）
- 入口は IP 制限 + ベーシック認証。設定は `config.php` の 1 か所だけ

要件と決めたことの経緯は `REQUIREMENTS.md`。

## 置き方（さくらのレンタルサーバー）

1. このフォルダをサーバーにアップロードする（`tests/`・`.git` は不要）。置き方は次のどちらか
   - **A. サブドメイン**（`mimamori.example.jp`）: `~/www/washi-mimamori/` に置き、コントロールパネルで公開フォルダを `washi-mimamori/public` にする
   - **B. 既存ドメインの下**（`example.com/apps/mimamori/`）: 公開フォルダの中（`~/www/example.com/apps/mimamori/`）にそのまま置く。
     直下の `.htaccess` が全リクエストを `public/` へ回し、`config.php`・`storage/`・`src/` は URL から届かない（404）
2. `config.example.php` を `config.php` にコピーして書き換える（サイト・トークン・通知先・IP・ユーザー名・パスワードのハッシュ）。
   最初は `'mail_driver' => 'log'` にしておくと、メールを送らずに `storage/mail.log` で文面を確かめられる
3. `storage/` に書き込めることを確認する（無ければ初回に作る）
4. 常時 SSL 化をオンにする（パスワードを平文で送らないため）
5. コントロールパネルの「CRON 設定」で 1 時間ごと、または 1 日 1 回（例: 毎日 10 時）実行する。
   1 日 1 回なら `config.php` の `down_after` を 1 に、`daily_report_hour` を実行時刻以下にする
   ```
   /usr/local/bin/php /home/<アカウント>/www/washi-mimamori/bin/check.php
   ```
   （B の置き方なら、置いたフォルダの `bin/check.php`）
6. 見守る各サイトの `.env` に、`config.php` と同じトークンを書く
   ```ini
   HEALTH_TOKEN=<トークン>        # php -r 'echo bin2hex(random_bytes(20)), PHP_EOL;'
   HEALTH_IPS=<このサーバーの IP>  # 任意。トークンが漏れても他から呼べなくなる
   ```

## 設定を変える

`config.php` を書き換えて保存するだけ（次の表示・次の cron から効く）。

- **IP が変わった**: `allow_ips`
- **パスワードを変える**: `php -r 'echo password_hash("新しいパスワード", PASSWORD_DEFAULT), PHP_EOL;'` の結果を `password_hash` に
- **サイトを足す**: `sites` に 1 件足す（キーは英数字。変えると別のサイト扱いになる）

## 確認

```
php tests/run.php     # 最後に failed: 0
```
偽の `/_health` を立てて、取得・記録・通知のルール・入口・画面を通しで確かめる。

## メモ

- 各サイトには `/_health?since=<前回の定期確認でサイトが返した checked_at>` を問い合わせる。期間が重ならず取りこぼしも無いので、
  cron の間隔は自由（初回は 24 時間分、止まっていた場合も最大 7 日分）。`since` を知らない古い Washi には同じ期間を覆う `hours` も付けて送る
  （多めに返るので最終発生で絞るが、件数は多めに出ることがある）
- 画面は直近 `screen_hours` 時間（既定 24）を取って見せるだけ。種類ごとの記録と通知は cron だけが行う（画面でも記録すると次の cron で二重に数えるため）。画面で先に見つけたエラーも次の cron で知らせる
- 記録は `storage/mimamori.db`（SQLite）。`keep_days`（既定 90 日）より古いものは cron が消す
