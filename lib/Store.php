<?php
/** All database access. One SQLite file, created on first use. */
class Store
{
    const COLS = ['id' => 'id', 'date' => 'date', 'type' => 'type', 'in_asset' => 'inAsset', 'in_qty' => 'inQty', 'out_asset' => 'outAsset', 'out_qty' => 'outQty',
        'fee_asset' => 'feeAsset', 'fee_qty' => 'feeQty', 'value_gbp' => 'valueGbp', 'fee_gbp' => 'feeGbp', 'wallet' => 'wallet', 'note' => 'note', 'source' => 'source', 'reviewed' => 'reviewed'];
    const NUMS = ['inQty', 'outQty', 'feeQty', 'valueGbp', 'feeGbp'];
    const EXTRA = ['acceptedShortfalls', 'cdcKinds', 'headerCcy', 'reportedYears'];
    public $db, $dir;
    private $reported;

    /** $reported is reported_years from the config: used until a year is marked or unmarked on the Tax page. */
    public function __construct(string $file, array $reported = [])
    {
        $this->reported = $reported;
        $this->dir = dirname($file);
        $this->db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 10]);
        $this->db->exec('CREATE TABLE IF NOT EXISTS txs (id TEXT PRIMARY KEY, date TEXT NOT NULL, type TEXT NOT NULL, in_asset TEXT, in_qty REAL, out_asset TEXT, out_qty REAL, fee_asset TEXT, fee_qty REAL,
            value_gbp REAL, fee_gbp REAL, value_fx_ccy TEXT, value_fx_amount REAL, fee_fx_ccy TEXT, fee_fx_amount REAL, wallet TEXT, note TEXT, source TEXT, reviewed INTEGER);
            CREATE TABLE IF NOT EXISTS prices (asset TEXT, day TEXT, gbp REAL NOT NULL, final INTEGER NOT NULL, PRIMARY KEY (asset, day)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS closes (product TEXT, day TEXT, close REAL NOT NULL, final INTEGER NOT NULL, PRIMARY KEY (product, day)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS chart_prices (id TEXT, day TEXT, gbp REAL NOT NULL, PRIMARY KEY (id, day)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS live (asset TEXT PRIMARY KEY, gbp REAL NOT NULL, ch REAL);
            CREATE TABLE IF NOT EXISTS lookups (name TEXT PRIMARY KEY, at INTEGER NOT NULL);
            CREATE TABLE IF NOT EXISTS settings (name TEXT PRIMARY KEY, value TEXT)');
    }
    public function run(string $sql, array $args = []): PDOStatement { $s = $this->db->prepare($sql); $s->execute($args); return $s; }
    public function atomic(callable $f)
    {
        $this->db->beginTransaction();
        try { $r = $f(); $this->db->commit(); return $r; } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function txs(): array { return array_map([$this, 'fromRow'], $this->run('SELECT * FROM txs ORDER BY date, id')->fetchAll()); }
    public function tx(string $id): ?array { $r = $this->run('SELECT * FROM txs WHERE id = ?', [$id])->fetch(); return $r ? $this->fromRow($r) : null; }
    public function ids(): array { return array_flip($this->run('SELECT id FROM txs')->fetchAll(PDO::FETCH_COLUMN)); }
    private function fromRow(array $r): array
    {
        $t = [];
        foreach (self::COLS as $c => $k) if ($r[$c] !== null) $t[$k] = in_array($k, self::NUMS, true) ? (float)$r[$c] : $r[$c];
        if ($r['value_fx_ccy'] !== null) $t['valueFx'] = ['ccy' => $r['value_fx_ccy'], 'amount' => (float)$r['value_fx_amount']];
        if ($r['fee_fx_ccy'] !== null) $t['feeFx'] = ['ccy' => $r['fee_fx_ccy'], 'amount' => (float)$r['fee_fx_amount']];
        return $t;
    }
    public function put(array $t): void
    {
        $v = [];
        foreach (self::COLS as $c => $k) $v[$c] = $k === 'reviewed' ? (int)!empty($t[$k]) : ($t[$k] ?? null);
        $v += ['value_fx_ccy' => $t['valueFx']['ccy'] ?? null, 'value_fx_amount' => $t['valueFx']['amount'] ?? null, 'fee_fx_ccy' => $t['feeFx']['ccy'] ?? null, 'fee_fx_amount' => $t['feeFx']['amount'] ?? null];
        $this->run('REPLACE INTO txs (' . implode(',', array_keys($v)) . ') VALUES (' . rtrim(str_repeat('?,', count($v)), ',') . ')', array_values($v));
    }
    public function get(string $k, $default = null) { $v = $this->run('SELECT value FROM settings WHERE name = ?', [$k])->fetchColumn(); return $v === false ? $default : json_decode($v, true); }
    public function set(string $k, $v): void { $this->run('REPLACE INTO settings VALUES (?, ?)', [$k, json_encode($v)]); }

    /** Tax years already reported to HMRC, each by the year it starts in. */
    public function reportedYears(): array { return array_map('intval', array_values((array)$this->get('reportedYears', $this->reported))); }

    /** asset => day => pounds */
    public function prices(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT asset, day, gbp FROM prices', PDO::FETCH_NUM) as $r) $out[$r[0]][$r[1]] = (float)$r[2];
        return $out;
    }
    /** Chart-only prices. CoinGecko id => day => pounds */
    public function chartPrices(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT id, day, gbp FROM chart_prices', PDO::FETCH_NUM) as $r) $out[$r[0]][$r[1]] = (float)$r[2];
        return $out;
    }
    public function live(): array { $out = []; foreach ($this->db->query('SELECT * FROM live') as $r) $out[$r['asset']] = ['gbp' => (float)$r['gbp'], 'ch' => $r['ch'] === null ? null : (float)$r['ch']]; return $out; }

    /** Same shape as the browser version's backup, so either can open the other's file. */
    public function backup(): array
    {
        $txs = array_map(function ($t) { $t['reviewed'] = !empty($t['reviewed']); return $t; }, $this->txs());
        return ['app' => 'portfolio-tracker', 'version' => 1, 'state' => ['txs' => $txs, 'live' => (object)$this->live(), 'liveAt' => $this->get('liveAt', 0) * 1000, 'backupAt' => time() * 1000, 'changedAt' => 0,
            'settings' => ['theme' => $this->get('theme', 'dark'), 'band' => $this->get('band', 'higher'), 'ids' => (object)$this->get('ids', []), 'usdAsCoin' => $this->get('usdAsCoin', false)]], 'prices' => (object)$this->prices(),
            // Everything the older version had no place for. Without it, a restore would lose accepted warnings, import choices and chart history.
            'extra' => ['settings' => (object)array_filter(array_combine(self::EXTRA, array_map([$this, 'get'], self::EXTRA)), function ($v) { return $v !== null; }),
                'closes' => $this->db->query('SELECT product, day, close FROM closes WHERE final = 1', PDO::FETCH_NUM)->fetchAll(), 'chart' => $this->db->query('SELECT id, day, gbp FROM chart_prices', PDO::FETCH_NUM)->fetchAll()]];
    }
    public function restore(array $b): int
    {
        $txs = $b['state']['txs'] ?? null;
        if (($b['app'] ?? '') !== 'portfolio-tracker' || !is_array($txs)) throw new InvalidArgumentException('not a backup');
        $types = array_keys(TYPES);
        foreach ($txs as $t) {
            if (!is_array($t) || !is_string($t['id'] ?? null) || !in_array($t['type'] ?? '', $types, true) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d/', is_string($t['date'] ?? null) ? $t['date'] : '')) throw new InvalidArgumentException('bad row');
            foreach (['in', 'out', 'fee'] as $s) if (!empty($t[$s . 'Asset']) && (!is_string($t[$s . 'Asset']) || !is_numeric($t[$s . 'Qty'] ?? null))) throw new InvalidArgumentException('bad row');
        }
        return $this->atomic(function () use ($b, $txs) {
            $this->db->exec('DELETE FROM txs; DELETE FROM prices; DELETE FROM live; DELETE FROM lookups; DELETE FROM closes');
            foreach ($txs as $t) $this->put($t);
            $today = gmdate('Y-m-d');
            foreach ((array)($b['prices'] ?? []) as $a => $days) foreach ((array)$days as $d => $p) if (is_numeric($p) && $d < $today) $this->run('REPLACE INTO prices VALUES (?, ?, ?, 1)', [(string)$a, $d, (float)$p]);
            $s = $b['state']['settings'] ?? [];
            $this->set('ids', array_filter((array)($s['ids'] ?? []), 'is_string')); $this->set('band', ($s['band'] ?? '') === 'basic' ? 'basic' : 'higher');
            $this->set('usdAsCoin', !empty($s['usdAsCoin']));
            $this->set('theme', ($s['theme'] ?? '') === 'light' ? 'light' : 'dark'); $this->set('liveAt', 0);
            if (is_array($x = $b['extra'] ?? null)) {
                foreach (self::EXTRA as $k) if (isset($x['settings'][$k]) && ($k === 'headerCcy' ? is_string($x['settings'][$k]) && isset(Currency::ALL[$x['settings'][$k]]) : is_array($x['settings'][$k]))) $this->set($k, $x['settings'][$k]); else $this->run('DELETE FROM settings WHERE name = ?', [$k]);
                $this->db->exec('DELETE FROM chart_prices');
                foreach (['closes' => 'REPLACE INTO closes VALUES (?, ?, ?, 1)', 'chart' => 'REPLACE INTO chart_prices VALUES (?, ?, ?)'] as $k => $sql) {
                    $q = $this->db->prepare($sql);
                    foreach ((array)($x[$k] ?? []) as $r) if (is_array($r) && count($r) === 3 && is_string($r[0]) && is_string($r[1]) && is_numeric($r[2])) $q->execute($r);
                }
            }
            return count($txs);
        });
    }
}
