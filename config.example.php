<?php
// washi-mimamori の設定。config.php という名前でコピーして書き換える（config.php は git に入れない）。
// 設定はこのファイルだけ。変えたら保存するだけで次の表示・次の cron から効く。
return [
    // ── 見守るサイト ──────────────────────────────────────────────
    // キー（英数字・_・-）は画面の URL と記録に使う。変えると別のサイト扱いになる
    //   url   : サイトのトップの URL（末尾の /_health は付けない）
    //   token : そのサイトの .env の HEALTH_TOKEN と同じ値
    //   warn_limit（任意）: このサイトだけ警告の上限を変える。0 で警告のメールを送らない
    //   notify（任意）    : false にするとメールを送らない（画面と記録だけ）
    'sites' => [
        'shop' => [
            'name'  => 'ショップ',
            'url'   => 'https://shop.example.jp',
            'token' => '',
        ],
        'members' => [
            'name'  => '会員サイト',
            'url'   => 'https://example.com/members',   // サブフォルダに置いたアプリなら、そのフォルダまで
            'token' => '',
        ],
        // 'intranet' => ['name' => '社内システム', 'url' => 'https://…', 'token' => '', 'notify' => false],
    ],

    // ── 通知 ─────────────────────────────────────────────────────
    'mail_to'   => ['you@example.jp'],          // 宛先（全員に同じ 1 通）
    // 差出人。このサーバーから送ってよいドメインのアドレスにする（さくらなら、さくらで使っている独自ドメインか初期ドメイン）。
    // 別のドメイン（gmail.com など）にすると SPF が合わず、Gmail に弾かれたり迷惑メールに入ったりする
    'mail_from' => 'mimamori@example.jp',
    'mail_from_name' => 'washi-mimamori',       // 差出人の名前
    'mail_subject_prefix' => '[mimamori]',      // 件名の頭（例: [mimamori] エラー: ショップ）。'' で付けない
    'mail_signature' => 'washi-mimamori',       // 本文の末尾の署名（-- の下。site_url はその下に付く）。'' で付けない
    'mail_driver' => 'mail',                    // mail: 送る / log: 送らずに storage/mail.log に書く（設置直後の確認用）
    'warn_limit' => 50,                         // その日の定期確認で取れた警告の合計がこの件数以上でメール（1 日 1 通）。0 で送らない
    'down_after' => 2,                          // 応答なしがこの回数続いたらメール（復旧したら 1 通）。cron が 1 日 1 回なら 1 に
    'daily_report_hour' => 8,                   // この時刻以降の最初の定期確認で、前回の報告からの全サイトのまとめを送る（異常なしでも）。null で送らない
    'site_url' => 'https://mimamori.example.jp/', // メールに載せる、この画面の URL

    // ── 画面の入口 ───────────────────────────────────────────────
    // 開ける IP（単一 IP か CIDR。複数可）。空 [] なら IP では絞らない
    'allow_ips' => ['203.0.113.10'],
    // ベーシック認証。両方空なら誰も入れない。
    // password_hash の作り方: php -r 'echo password_hash("パスワード", PASSWORD_DEFAULT), PHP_EOL;'
    'user'          => 'admin',
    'password_hash' => '',

    // ── その他 ───────────────────────────────────────────────────
    'screen_hours' => 24,        // 画面に出す件数の期間（直近 N 時間。1〜168）。通知と記録には関係しない
    'timeout'   => 10,           // 1 サイトの取得を待つ秒数
    'keep_days' => 90,           // 記録を残す日数
    'timezone'  => 'Asia/Tokyo',
];
