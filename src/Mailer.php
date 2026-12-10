<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 通知メール。宛先は config の mail_to（全員に 1 通）。送った・送れなかったにかかわらず mails 表に残す。
 * mail_driver が log なら送らずに storage/mail.log へ書く（設置直後の確認・テスト用）。
 *
 * 送り方は Washi の washi/mail（Washi\Mail\Mail）と同じ（Gmail などに弾かれにくくするため。依存はせず写している）:
 *   - Envelope From（-f）を From とそろえる。未指定だとサーバーのドメインになり SPF がそろわず、Gmail に届かないことがある
 *   - 本文は UTF-8 + base64 を 76 文字で改行（1 行のままだと配送途中で分割されて DKIM が壊れる）、改行は CRLF
 *   - 件名・差出人名は RFC 2047 で、文字の途中で切らずに折り返す
 *   - アドレスは記号の少ない形だけ受け付ける（ヘッダーへの差し込み・シェルへの受け渡しを防ぐ）
 */
final class Mailer
{
    public function __construct(private array $config, private Store $store) {}

    public function send(string $subject, string $body, int $now): bool
    {
        $at = date('Y-m-d H:i:s', $now);
        $subject = self::oneLine($subject);
        $to = $this->config['mail_to'];
        $from = (string)$this->config['mail_from'];

        if ($this->config['mail_driver'] === 'log') {
            $ok = file_put_contents($this->config['storage'] . '/mail.log',
                "=== $at\nFrom: " . ($from ?: '（未設定）') . "\nTo: " . implode(', ', $to) . "\nSubject: $subject\n\n$body\n\n", FILE_APPEND | LOCK_EX) !== false;
        } else {
            $error = $this->deliver($from, (string)$this->config['mail_from_name'], $to, $subject, $body);
            if ($error !== null) error_log("washi-mimamori mail: $error");
            $ok = $error === null;
        }
        $this->store->addMail($at, $subject, $body, $ok);
        return $ok;
    }

    /** このクラスが受け付けるアドレスか（washi/mail と同じ判定） */
    public static function isAddress(string $address): bool
    {
        return preg_match('/^[^\s"(),:;<>@\[\]\\\\]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/D', $address) === 1
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return string|null 送れなかった理由。送れたら null */
    private function deliver(string $from, string $fromName, array $to, string $subject, string $body): ?string
    {
        if ($from === '') return '差出人（mail_from）がありません';
        if (!$to) return '宛先（mail_to）がありません';
        foreach (array_merge([$from], $to) as $address) {
            if (!self::isAddress($address)) return 'メールアドレスが正しくありません: ' . self::oneLine($address);
        }

        $headers = [
            'From: ' . self::mailbox($from, $fromName),
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        // シェルに渡る値なので、記号の少ないアドレスのときだけ付ける
        $params = preg_match('/^[A-Za-z0-9._+=-]+@[A-Za-z0-9.-]+$/D', $from) ? '-f' . $from : '';
        $body = (string)preg_replace('/\r\n|\r|\n/', "\r\n", $body);

        $ok = @mail(implode(",\r\n ", $to), self::encode($subject), chunk_split(base64_encode($body)), implode("\r\n", $headers), $params);
        return $ok ? null : 'mail() が失敗しました';
    }

    /** ヘッダーに入れる値から改行などの制御文字を取り除く */
    private static function oneLine(string $value): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
    }

    private static function mailbox(string $address, string $name): string
    {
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
