<?php
// washi-mimamori の設定。config.php という名前でコピーして書き換える（config.php は git に入れない）。
// 変えたら保存するだけで次の表示・次の cron から効く。
// 画面の入口（ユーザー名・パスワード・開ける IP）はここには書かない。画面を最初に開いたときに設定し、あとは画面の「入口の設定」で変える
// （storage/access.json に入る。置いてから設定するまでの間も守りたいときは、手元で php bin/setup.php を実行して作り、一緒にアップロードする）。
return [
    // ── 見守るサイト ──────────────────────────────────────────────
    // キー（英数字・_・-）は画面の URL と記録に使う。変えると別のサイト扱いになる
    //   url   : サイトのトップの URL（末尾の /_health は付けない）
    //   token : そのサイトの .env の HEALTH_TOKEN と同じ値
    //   warn_limit（任意）: このサイトだけ警告の上限を変える。0 で警告のメールを送らない
    //   notify（任意）    : false にするとメールを送らない（画面と記録だけ）
    //   ignore（任意）    : 無視する種類の fp の一覧（画面のサイト詳細で内容の下に出る記号）。直せない既知のエラーや、
    //                       数えなくてよい警告を、画面・件数・通知から外す。例: 'ignore' => ['3fa2c1d9e0b7', 'unparsed']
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
    'cert_warn_days' => 14,                     // https のサイトの SSL 証明書の残りがこの日数以下でエラー（1 日 1 通）。0 で見ない
    // 外部の死活監視（任意）。定期確認が終わるたびにこの URL を開く。healthchecks.io などに登録しておくと、
    // 監視サイト自体（cron・サーバー）が止まったときに、そのサービスから知らせが来る。'' で使わない
    'heartbeat_url' => '',

    // ── その他 ───────────────────────────────────────────────────
    'screen_hours' => 24,        // 画面に出す件数の期間（直近 N 時間。1〜168）。通知と記録には関係しない
    'timeout'   => 10,           // 1 サイトの取得を待つ秒数
    'keep_days' => 90,           // 記録を残す日数
    'timezone'  => 'Asia/Tokyo',
];
