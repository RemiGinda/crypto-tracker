<?php
/**
 * Automatic backups. After every change, a complete copy of the database goes into a folder of its own.
 * They sit on the same machine as the records, so Download backup is still needed for a copy somewhere else.
 * Off unless backup_dir is set in the config.
 */
class Backup
{
    const NAME = '/^tracker-(\d{4}-\d\d-\d\d)-\d{6}-\d{3}-\d+tx\.sqlite$/';
    const NEWEST = 50, DAYS = 90; // keeps the newest 50, the last of each day for 90 days, and the last of every month for good
    private $db, $dir;

    public function __construct(array $config) { $this->db = $config['database']; $this->dir = rtrim($config['backup_dir'] ?? '', '/\\'); }
    public function on(): bool { return $this->dir !== ''; }

    /** Never throws: the change it follows is already saved, so a failed backup must only be reported. */
    public function run(Store $store): bool
    {
        if (!$this->on()) return false;
        $why = '';
        try { $this->take(); } catch (Throwable $e) { $why = $e->getMessage(); error_log('portfolio backup: ' . $e); }
        try { $store->set('backupError', $why); } catch (Throwable $e) { error_log('portfolio backup: ' . $e); }
        return $why === '';
    }
    private function take(): void
    {
        if (!is_dir($this->dir) || !is_writable($this->dir)) throw new RuntimeException('The backup folder is missing or can\'t be written to.');
        $tmp = $this->dir . '/.part-' . bin2hex(random_bytes(6));
        try {
            // SQLite makes the copy itself, so it's complete even if something else is using the database.
            $from = $this->open($this->db); $s = $from->prepare('VACUUM INTO ?'); $s->execute([$tmp]);
            $copy = $this->open($tmp);
            if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') throw new RuntimeException('The backup didn\'t pass its check.');
            $n = (int)$copy->query('SELECT COUNT(*) FROM txs')->fetchColumn(); $copy = null;
            @chmod($tmp, 0640);
            $t = microtime(true);
            $name = 'tracker-' . gmdate('Y-m-d-His', (int)$t) . sprintf('-%03d-%dtx.sqlite', (int)(($t - (int)$t) * 1000), $n);
            if (!rename($tmp, $this->dir . '/' . $name)) throw new RuntimeException('The backup couldn\'t be put in its folder.');
        } finally { $s = $from = $copy = null; if (is_file($tmp)) @unlink($tmp); }
        $this->prune();
    }
    private function open(string $f): PDO { return new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]); }

    /** Names start with the time, so the newest is first. */
    public function files(): array
    {
        $f = array_values(array_filter(@scandir($this->dir) ?: [], function ($n) { return (bool)preg_match(self::NAME, $n); }));
        rsort($f); return $f;
    }
    private function prune(): void
    {
        $days = $months = []; $from = gmdate('Y-m-d', time() - self::DAYS * 86400);
        foreach ($this->files() as $i => $n) {
            preg_match(self::NAME, $n, $m); $d = $m[1]; $mo = substr($d, 0, 7);
            $keep = $i < self::NEWEST || (!isset($days[$d]) && $d >= $from) || !isset($months[$mo]);
            $days[$d] = $months[$mo] = true;
            if (!$keep) @unlink($this->dir . '/' . $n);
        }
    }
    /** When the newest backup was made, or 0. */
    public function last(): int { $f = $this->files(); return $f ? self::time($f[0]) : 0; }
    private static function time(string $name): int { return (int)strtotime(substr($name, 8, 10) . ' ' . substr($name, 19, 2) . ':' . substr($name, 21, 2) . ':' . substr($name, 23, 2) . ' UTC'); }
    /** What's wrong with the backups right now, in words, or null if they're fine. */
    public function problem(Store $store): ?string
    {
        if (!$this->on()) return null;
        $last = $this->last(); $why = (string)$store->get('backupError', '');
        if ($why !== '' || !$last || $last < $store->get('changedAt', 0)) return 'Your latest changes are saved but not backed up.' . ($why !== '' ? " $why" : '');
        return null;
    }
}
