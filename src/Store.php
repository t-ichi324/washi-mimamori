<?php
declare(strict_types=1);

namespace Mimamori;

/**
 * 記録の保存先（SQLite 1 ファイル。表は初回に自動で作る）。
 *
 *   checks  定期確認 1 回 1 行（状態・件数・取得した JSON）。source: cron（以前の版は画面の分 screen も残していた）、upto: サイト側の checked_at（次の since）
 *   issues  エラー・警告の種類（fp）ごと、日ごとの記録（最終発生の日に入れる）。cron の分だけ。通知したら notified_at
 *   seen    その種類を初めて見た日（NEW の判定）。消さない
 *   state   サイトごとの通知の状態（応答なしの連続回数・警告上限の通知日）
 *   mails   送ったメール（送れなかったものも残す）
 *   meta    日次の報告を送った日・最後の定期確認の日時
 */
final class Store
{
    private \PDO $pdo;

    public function __construct(string $path)
    {
        $this->pdo = new \PDO('sqlite:' . $path);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS checks (id INTEGER PRIMARY KEY, site TEXT NOT NULL, checked_at TEXT NOT NULL, status TEXT NOT NULL,
                errors INTEGER NOT NULL DEFAULT 0, warnings INTEGER NOT NULL DEFAULT 0, http_code INTEGER NOT NULL DEFAULT 0, message TEXT NOT NULL DEFAULT '', payload TEXT);
            CREATE INDEX IF NOT EXISTS checks_site ON checks (site, checked_at);
            CREATE TABLE IF NOT EXISTS issues (site TEXT NOT NULL, day TEXT NOT NULL, fp TEXT NOT NULL, level TEXT NOT NULL, message TEXT NOT NULL,
                count INTEGER NOT NULL, first TEXT NOT NULL, last TEXT NOT NULL, notified_at TEXT, PRIMARY KEY (site, day, fp));
            CREATE TABLE IF NOT EXISTS seen (site TEXT NOT NULL, fp TEXT NOT NULL, first_day TEXT NOT NULL, PRIMARY KEY (site, fp));
            CREATE TABLE IF NOT EXISTS state (site TEXT PRIMARY KEY, fail_count INTEGER NOT NULL DEFAULT 0, down_notified INTEGER NOT NULL DEFAULT 0, warn_day TEXT);
            CREATE TABLE IF NOT EXISTS mails (id INTEGER PRIMARY KEY, sent_at TEXT NOT NULL, subject TEXT NOT NULL, body TEXT NOT NULL, ok INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
            SQL);
        // 後から足した列（古い記録ファイルにも足す）
        $cols = array_column($this->all('PRAGMA table_info(checks)'), 'name');
        if (!in_array('source', $cols, true)) $this->pdo->exec("ALTER TABLE checks ADD COLUMN source TEXT NOT NULL DEFAULT 'cron'");
        if (!in_array('upto', $cols, true)) $this->pdo->exec('ALTER TABLE checks ADD COLUMN upto TEXT');
    }

    public function addCheck(string $site, string $at, string $source, string $status, int $errors, int $warnings, int $httpCode, string $message, ?string $payload, ?string $upto): void
    {
        $this->run('INSERT INTO checks (site, checked_at, source, status, errors, warnings, http_code, message, payload, upto) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$site, $at, $source, $status, $errors, $warnings, $httpCode, $message, $payload, $upto]);
    }

    /** 最後に応答が取れた定期確認の、サイト側の時刻（次はここより後を取る）。まだ無ければ null */
    public function lastUpto(string $site): ?string
    {
        $v = $this->value("SELECT upto FROM checks WHERE site = ? AND source = 'cron' AND status <> 'down' AND upto IS NOT NULL ORDER BY id DESC LIMIT 1", [$site]);
        return $v === null ? null : (string)$v;
    }

    /**
     * 定期確認で取れたエラー・警告の合計（$after より後に確認した分。各回の期間は重ならないので足せば期間の合計）
     * @return array{errors: int, warnings: int}
     */
    public function totals(string $site, string $after): array
    {
        $row = $this->all("SELECT COALESCE(SUM(errors), 0) errors, COALESCE(SUM(warnings), 0) warnings FROM checks WHERE site = ? AND source = 'cron' AND status <> 'down' AND checked_at > ?",
            [$site, $after])[0];
        return ['errors' => (int)$row['errors'], 'warnings' => (int)$row['warnings']];
    }

    /** $after より後に最終発生した種類のうち、初めて見たもの（NEW）の数 */
    public function newSince(string $site, string $after): int
    {
        return (int)$this->value('SELECT COUNT(*) FROM issues i JOIN seen s ON s.site = i.site AND s.fp = i.fp WHERE i.site = ? AND s.first_day = i.day AND i.last > ?',
            [$site, $after]);
    }

    /** その種類をこのサイトで見たことがあるか（画面の NEW 表示用。記録はしない） */
    public function isSeen(string $site, string $fp): bool
    {
        return $this->value('SELECT 1 FROM seen WHERE site = ? AND fp = ?', [$site, $fp]) !== null;
    }

    /** 定期確認の履歴（新しい順）。以前は画面で開いた分も残していたので、それは除く */
    public function checks(string $site, int $limit): array
    {
        return $this->all("SELECT * FROM checks WHERE site = ? AND source = 'cron' ORDER BY id DESC LIMIT " . $limit, [$site]);
    }

    /**
     * 日ごとのまとめ（$fromDay 以降、定期確認の分）。一覧の「7 日」の表示用
     * @return array<string, array<string, array{errors: int, warnings: int, down: int, checks: int}>> サイト => 日 => まとめ
     */
    public function daily(string $fromDay): array
    {
        $out = [];
        foreach ($this->all(<<<'SQL'
            SELECT site, substr(checked_at, 1, 10) day, SUM(errors) errors, SUM(warnings) warnings, SUM(status = 'down') down,
                SUM(status = 'error') bad, SUM(status = 'warn') warn, COUNT(*) checks
            FROM checks WHERE source = 'cron' AND checked_at >= ? GROUP BY site, day
            SQL, [$fromDay]) as $r) {
            $out[$r['site']][$r['day']] = array_map('intval', array_diff_key($r, ['site' => 1, 'day' => 1]));
        }
        return $out;
    }

    /**
     * その日の記録に足す。確認ごとの期間は重ならないので件数は足し算。
     * @return bool その種類をこのサイトで初めて見たか（＝その日 NEW）
     */
    public function saveIssue(string $site, string $day, array $issue): bool
    {
        $this->run(<<<'SQL'
            INSERT INTO issues (site, day, fp, level, message, count, first, last) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (site, day, fp) DO UPDATE SET level = excluded.level, message = excluded.message,
                count = issues.count + excluded.count, first = MIN(issues.first, excluded.first), last = MAX(issues.last, excluded.last)
            SQL, [$site, $day, $issue['fp'], $issue['level'], $issue['message'], $issue['count'], $issue['first'], $issue['last']]);
        $this->run('INSERT OR IGNORE INTO seen (site, fp, first_day) VALUES (?, ?, ?)', [$site, $issue['fp'], $day]);
        return $this->value('SELECT first_day FROM seen WHERE site = ? AND fp = ?', [$site, $issue['fp']]) === $day;
    }

    /** その日の記録。NEW（その日に初めて見た）を is_new に入れる */
    public function issues(string $site, string $day): array
    {
        return $this->all(<<<'SQL'
            SELECT i.*, (s.first_day = i.day) AS is_new FROM issues i LEFT JOIN seen s ON s.site = i.site AND s.fp = i.fp
            WHERE i.site = ? AND i.day = ? ORDER BY i.level = 'error' DESC, i.count DESC, i.last DESC
            SQL, [$site, $day]);
    }

    /** 記録（$day を含む直近 $days 日分）。新しい日から。NEW（その日に初めて見た）を is_new に入れる */
    public function recentIssues(string $site, string $day, int $days): array
    {
        $from = date('Y-m-d', strtotime("$day -" . ($days - 1) . ' days'));
        return $this->all(<<<'SQL'
            SELECT i.*, (s.first_day = i.day) AS is_new FROM issues i LEFT JOIN seen s ON s.site = i.site AND s.fp = i.fp
            WHERE i.site = ? AND i.day <= ? AND i.day >= ? ORDER BY i.day DESC, i.level = 'error' DESC, i.count DESC, i.last DESC
            SQL, [$site, $day, $from]);
    }

    /** まだ知らせていないエラー（$fromDay 以降の日の分） */
    public function unnotifiedErrors(string $site, string $fromDay): array
    {
        return $this->all(<<<'SQL'
            SELECT i.*, (s.first_day = i.day) AS is_new FROM issues i LEFT JOIN seen s ON s.site = i.site AND s.fp = i.fp
            WHERE i.site = ? AND i.day >= ? AND i.level = 'error' AND i.notified_at IS NULL ORDER BY i.count DESC
            SQL, [$site, $fromDay]);
    }

    /** @param list<array{day: string, fp: string}> $issues */
    public function markNotified(string $site, array $issues, string $at): void
    {
        foreach ($issues as $i) $this->run('UPDATE issues SET notified_at = ? WHERE site = ? AND day = ? AND fp = ?', [$at, $site, $i['day'], $i['fp']]);
    }

    public function state(string $site): array
    {
        $row = $this->all('SELECT * FROM state WHERE site = ?', [$site])[0] ?? null;
        return $row ?? ['site' => $site, 'fail_count' => 0, 'down_notified' => 0, 'warn_day' => null];
    }

    public function saveState(array $s): void
    {
        $this->run('INSERT OR REPLACE INTO state (site, fail_count, down_notified, warn_day) VALUES (?, ?, ?, ?)',
            [$s['site'], (int)$s['fail_count'], (int)$s['down_notified'], $s['warn_day']]);
    }

    public function addMail(string $at, string $subject, string $body, bool $ok): void
    {
        $this->run('INSERT INTO mails (sent_at, subject, body, ok) VALUES (?, ?, ?, ?)', [$at, $subject, $body, (int)$ok]);
    }

    public function mails(int $limit): array
    {
        return $this->all('SELECT * FROM mails ORDER BY id DESC LIMIT ' . $limit);
    }

    public function meta(string $key): ?string
    {
        $v = $this->value('SELECT v FROM meta WHERE k = ?', [$key]);
        return $v === null ? null : (string)$v;
    }

    public function setMeta(string $key, string $value): void
    {
        $this->run('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)', [$key, $value]);
    }

    /** $days 日より古い記録を消す（seen は残す） */
    public function purge(int $days, int $now): void
    {
        if ($days <= 0) return;
        $day = date('Y-m-d', $now - $days * 86400);
        $this->run('DELETE FROM checks WHERE checked_at < ?', [$day]);
        $this->run('DELETE FROM issues WHERE day < ?', [$day]);
        $this->run('DELETE FROM mails WHERE sent_at < ?', [$day]);
    }

    private function run(string $sql, array $params = []): void
    {
        $this->pdo->prepare($sql)->execute($params);
    }

    private function all(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    private function value(string $sql, array $params = []): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }
}
