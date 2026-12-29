<?php
/**
 * Income from your own Ethereum validator, read from Etherscan and added to the transaction list.
 * It reaches a wallet in three ways: beacon chain withdrawals, payments from block builders, and tips on blocks the validator built itself.
 * Money you sent in yourself and deposits coming back aren't income. Anything unclear waits for you to decide.
 * The first sync only shows what it found. After you've added it, new income is added by itself.
 * Each wallet is one of these objects, with its own number, settings and first look. The first wallet is number 1.
 */
class StakingError extends Exception {}

class Staking
{
    const API = 'https://api.etherscan.io/v2/api';
    const DEPOSIT = '0x00000000219ab540356cbb839cbe05303d7705fa';
    const PAGE = 1000;
    const SETTLE = 1200;     // leave the newest 20 minutes until the chain can no longer change them
    const TOP_YIELD = 0.06;  // a validator earns about 3% a year, so more than this means part of the deposit is coming back
    const WALLET = 'Validator';
    const KINDS = ['w' => 'Withdrawal from the validator', 't' => 'Payment for a block', 'b' => 'Tips on a block it built', 'i' => 'Payment for a block, through a contract'];
    private $store, $file, $shared, $url, $slot;
    private static $last = 0.0; // shared, because the wallets usually share a key and its limits

    /** $url is only changed by the tests. */
    public function __construct(Store $store, string $url = self::API, int $slot = 1)
    {
        $this->store = $store; $this->url = $url; $this->slot = $slot; $this->shared = $store->dir . '/etherscan.key'; $this->file = $slot === 1 ? $this->shared : $store->dir . "/etherscan-$slot.key";
        $store->db->exec('CREATE TABLE IF NOT EXISTS chain (id TEXT PRIMARY KEY, at INTEGER NOT NULL, block INTEGER NOT NULL, kind TEXT NOT NULL, eth REAL NOT NULL, who TEXT, validator TEXT, status TEXT NOT NULL, income REAL, why TEXT, slot INTEGER NOT NULL DEFAULT 1)');
        $new = function () { return !in_array('slot', $this->store->db->query('PRAGMA table_info(chain)')->fetchAll(PDO::FETCH_COLUMN, 1), true); };
        if ($new()) try { $store->db->exec('ALTER TABLE chain ADD COLUMN slot INTEGER NOT NULL DEFAULT 1'); } catch (PDOException $e) { if ($new()) throw $e; /* otherwise another request just added it */ }
    }

    // ---- the list of wallets
    /** @return Staking[] by number, the first wallet always included */
    public static function all(Store $store, string $url = self::API): array
    {
        $out = [];
        foreach (array_merge([1], array_map('intval', (array)$store->get('stakingWallets', []))) as $n) $out[$n] = new self($store, $url, $n);
        return $out;
    }
    /** Numbers are never used twice, so payments from a removed wallet can't end up under a new one. A number whose usual name is in use is skipped. */
    public static function create(Store $store, string $url = self::API): self
    {
        return $store->atomic(function () use ($store, $url) {
            $n = (int)$store->get('stakingLast', 1) + 1; while (self::nameProblem($store, self::usual($n)) !== '') $n++;
            $store->set('stakingLast', $n);
            $store->set('stakingWallets', array_merge((array)$store->get('stakingWallets', []), [$n]));
            return new self($store, $url, $n);
        });
    }
    /** Stops following this wallet. What it added stays in the transaction list. */
    public function remove(): bool
    {
        if ($this->slot === 1 || !$this->saveKey('')) return false;
        $this->store->atomic(function () {
            $this->store->run('DELETE FROM chain WHERE slot = ?', [$this->slot]); $this->store->run('DELETE FROM settings WHERE name = ?', [$this->setting()]);
            $this->store->set('stakingWallets', array_values(array_diff((array)$this->store->get('stakingWallets', []), [$this->slot])));
        });
        return true;
    }
    public function slot(): int { return $this->slot; }
    private static function usual(int $slot): string { return self::WALLET . ($slot === 1 ? '' : ' ' . $slot); }
    public function name(): string { return $this->info()['name'] ?: self::usual($this->slot); }
    public function named(): bool { return $this->name() !== self::usual($this->slot); }
    public static function cleanName(string $n): string { return trim((string)preg_replace('/[\s\p{Z}\p{C}]+/u', ' ', $n)); }
    /** Why a name can't be used, or '' if it can. $for is the wallet it's meant for, if there is one already. */
    public static function nameProblem(Store $store, string $name, ?self $for = null): string
    {
        if ($name === '') return 'The wallet needs a name.';
        if (!preg_match('/^.{1,40}$/u', $name)) return 'That name is too long. Use up to 40 characters.';
        if (!preg_match('/[\p{L}\p{N}]/u', $name)) return 'The name needs at least one letter or number.';
        $same = function (string $x) use ($name) { return (bool)preg_match('/^' . preg_quote($name, '/') . '$/iu', $x); }; $mine = $for ? $for->info()['address'] : '';
        foreach (self::all($store) as $n => $s) if ((!$for || $n !== $for->slot) && $same($s->name())) return 'Another of your wallets already has that name.';
        foreach ((array)$store->get('watch', []) as $a => $w) if ($a !== $mine && $same((string)$w['name'])) return 'Another of your wallets already has that name.';
        // Payments from a removed wallet are only told apart by their name.
        if (!$for || !$same(self::usual($for->slot))) foreach ($store->run("SELECT DISTINCT wallet FROM txs WHERE source = 'etherscan' AND wallet IS NOT NULL AND id NOT IN (SELECT id FROM chain)")->fetchAll(PDO::FETCH_COLUMN) as $x)
            if ($same($x) && !($for && $same($for->name()))) return 'Payments from a wallet you removed still have that name.';
        return '';
    }
    /** Only the label changes. Payments belong to a wallet by its number, so nothing is read again. Rows it added follow, unless you typed another name on them. */
    public function rename(string $name): void
    {
        $this->store->atomic(function () use ($name) {
            $old = $this->name(); $a = $this->info()['address']; $this->save(['name' => $name]);
            $this->store->run("UPDATE txs SET wallet = ? WHERE wallet = ? AND source IN ('etherscan', 'wallet') AND id NOT IN (SELECT id FROM chain WHERE slot <> ?)", [$name, $old, $this->slot]);
            $w = (array)$this->store->get('watch', []);
            if ($a !== '' && ($w[$a]['name'] ?? null) === $old) { $w[$a]['name'] = $name; $this->store->set('watch', $w); }
        });
    }
    /** Payment id => name of the wallet it reached */
    public static function names(Store $store): array
    {
        $names = array_map(function ($s) { return $s->name(); }, self::all($store)); $out = [];
        foreach ($store->run('SELECT id, slot FROM chain') as $r) if (isset($names[$r['slot']])) $out[$r['id']] = $names[$r['slot']];
        return $out;
    }
    /** Addresses of your other staking wallets. ETH from those is only moving, not income. */
    private function others(): array
    {
        $out = [];
        foreach (self::all($this->store) as $n => $s) if ($n !== $this->slot && ($a = $s->info()['address']) !== '') $out[$a] = true;
        return $out;
    }
    public function taken(string $address): bool { return isset($this->others()[strtolower($address)]); }
    /** "Same answer for this sender from now on" counts for every wallet. This wallet's own answer comes first. */
    private function senders(): array
    {
        $out = $this->info()['senders'];
        foreach (self::all($this->store) as $s) $out += $s->info()['senders'];
        return $out;
    }

    // ---- settings. The key has a file of its own, so it's never in the database, its copies or a downloaded backup.
    // A wallet without a key of its own uses the first wallet's.
    public function hasOwnKey(): bool { return is_file($this->file) && filesize($this->file) > 0; }
    public function hasKey(): bool { return $this->hasOwnKey() || (is_file($this->shared) && filesize($this->shared) > 0); }
    private function key(): string { return trim((string)@file_get_contents($this->hasOwnKey() ? $this->file : $this->shared)); }
    public static function validKey(string $k): bool { return (bool)preg_match('/^[A-Za-z0-9]{20,64}$/', $k); }
    public function saveKey(string $k): bool
    {
        if ($k === '') { @unlink($this->file); return !is_file($this->file); }
        if (!self::validKey($k)) return false;
        $tmp = $this->file . '.' . bin2hex(random_bytes(4)); $old = umask(0177);
        $ok = @file_put_contents($tmp, $k) !== false && @rename($tmp, $this->file); umask($old);
        if (!$ok) @unlink($tmp);
        return $ok;
    }
    private function setting(): string { return 'staking' . ($this->slot === 1 ? '' : $this->slot); }
    public function info(): array { return (array)$this->store->get($this->setting(), []) + ['name' => '', 'address' => '', 'auto' => false, 'at' => 0, 'error' => '', 'errorSince' => 0, 'senders' => []]; }
    private function save(array $x): void { $this->store->set($this->setting(), $x + $this->info()); }
    public function ready(): bool { return $this->info()['address'] !== '' && $this->hasKey(); }
    public function setAddress(string $a): bool
    {
        $a = strtolower($a);
        if ($a !== '' && !preg_match('/^0x[0-9a-f]{40}$/', $a)) return false;
        if ($a !== '' && $this->taken($a)) return false;
        if ($a !== $this->info()['address']) $this->forget(['address' => $a, 'senders' => [], 'at' => 0]);
        return true;
    }
    /** After records are replaced or wiped, start over with a preview instead of guessing what should be there. */
    public function forget(array $x = []): void { $this->store->run('DELETE FROM chain WHERE slot = ?', [$this->slot]); $this->save($x + ['auto' => false, 'error' => '', 'errorSince' => 0]); }

    // ---- reading Etherscan
    /** Also used by Activity, with the same key and limits. */
    public function get(array $q, int $try = 0)
    {
        $gap = 0.4 - (microtime(true) - self::$last); if ($gap > 0) usleep((int)($gap * 1e6)); // the free plan allows 3 calls a second
        self::$last = microtime(true);
        $c = curl_init($this->url . '?' . http_build_query(['chainid' => 1] + $q + ['apikey' => $this->key()]));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => 'portfolio-tracker', CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); $no = curl_errno($c); unset($c);
        // Messages never include the address of the request, because the key is in it.
        if ($body === false) throw new StakingError("Couldn't reach Etherscan (connection error $no).");
        $j = json_decode($body, true); $said = is_array($j) && is_string($j['result'] ?? null) ? $j['result'] : '';
        if (($code === 429 || stripos($said, 'rate limit') !== false) && $try < 3) { sleep(1 + $try); return $this->get($q, $try + 1); }
        if ($code !== 200 || !is_array($j)) throw new StakingError("Etherscan answered with error $code. It will be tried again.");
        if (stripos($said, 'api key') !== false) throw new StakingError('Etherscan didn\'t accept the API key. A new key can take a few minutes to start working.');
        if (isset($j['jsonrpc']) && $q['action'] === 'eth_call') return [$said]; // empty when the contract has no answer
        if (isset($j['jsonrpc'])) { if (!is_array($j['result'] ?? null)) throw new StakingError('Etherscan didn\'t send a block or transaction that was asked for.'); return $j['result']; }
        if (is_array($j['result'] ?? null) && (($j['status'] ?? '') === '1' || !$j['result'])) return $j['result'];
        throw new StakingError('Etherscan said: ' . clip(str_replace($this->key(), '…', $said ?: (string)($j['message'] ?? 'nothing useful')), 160));
    }
    /** Every row of one list from $from on, oldest first. Etherscan stops at 10,000 rows per search, so each page starts at the last block seen. */
    public function rows(string $action, string $address, int $from): array
    {
        $all = [];
        for ($i = 0; $i < 100; $i++) {
            $r = $this->get(['module' => 'account', 'action' => $action, 'address' => $address, 'startblock' => $from, 'endblock' => 999999999, 'page' => 1, 'offset' => self::PAGE, 'sort' => 'asc']);
            foreach ($r as $x) $all[json_encode($x)] = $x;
            if (count($r) < self::PAGE) return array_values($all);
            $next = (int)end($r)['blockNumber'];
            if ($next <= $from) throw new StakingError('One block has more payments than can be read.');
            $from = $next;
        }
        throw new StakingError('This wallet has too many transactions to read.');
    }
    private function built(string $address, array $have): array
    {
        $all = [];
        for ($p = 1; $p <= 10; $p++) {
            $r = $this->get(['module' => 'account', 'action' => 'getminedblocks', 'address' => $address, 'blocktype' => 'blocks', 'page' => $p, 'offset' => self::PAGE]);
            foreach ($r as $x) $all[] = $x;
            if (count($r) < self::PAGE || isset($have['eth:b:' . end($r)['blockNumber']])) break; // newest come first
        }
        return $all;
    }

    /** Looks for anything new. Returns how many rows were added to the transaction list. */
    public function sync(): int
    {
        $lock = fopen($this->store->dir . '/staking.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new StakingError('A sync is already running. Try again in a minute.');
        try {
            $n = $this->run(); $this->save(['at' => time(), 'error' => '', 'errorSince' => 0]); return $n;
        } catch (StakingError $e) { $this->save(['error' => $e->getMessage(), 'errorSince' => $this->info()['errorSince'] ?: time()]); throw $e; }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }
    private function run(): int
    {
        if (!$this->ready()) throw new StakingError('Add the wallet address and an Etherscan API key first.');
        $me = $this->info()['address']; $have = $this->store->run('SELECT id, 1 FROM chain')->fetchAll(PDO::FETCH_KEY_PAIR);
        $from = max(0, (int)$this->store->run('SELECT MAX(block) FROM chain WHERE slot = ?', [$this->slot])->fetchColumn() - 7200); $new = []; $until = time() - self::SETTLE;
        $add = function (string $id, $at, $block, string $kind, float $eth, string $who = '', string $val = '') use (&$new, $have, $until) {
            if (isset($have[$id]) || $at > $until || $eth <= 0) return;
            $new[$id] = ['id' => $id, 'at' => (int)$at, 'block' => (int)$block, 'kind' => $kind, 'eth' => $eth, 'who' => $who, 'validator' => $val];
        };
        foreach ($this->rows('txsBeaconWithdrawal', $me, $from) as $x) if (strtolower($x['address']) === $me) $add('eth:w:' . $x['withdrawalIndex'], $x['timestamp'], $x['blockNumber'], 'w', $x['amount'] / 1e9, '', (string)$x['validatorIndex']);
        foreach ($this->rows('txlist', $me, $from) as $x) {
            if (($x['isError'] ?? '0') !== '0' || ($x['txreceipt_status'] ?? '1') === '0') continue;
            $f = strtolower($x['from']); $to = strtolower($x['to'] ?? '');
            if ($f === $me && $to === self::DEPOSIT) $add('eth:d:' . $x['hash'], $x['timeStamp'], $x['blockNumber'], 'd', $x['value'] / 1e18);
            elseif ($to === $me && $f !== $me) $add('eth:t:' . $x['hash'], $x['timeStamp'], $x['blockNumber'], 't', $x['value'] / 1e18, $f);
        }
        foreach ($this->rows('txlistinternal', $me, $from) as $x) if (($x['isError'] ?? '0') === '0' && strtolower($x['to'] ?? '') === $me && strtolower($x['from']) !== $me)
            $add('eth:i:' . $x['hash'] . ':' . ($x['traceId'] ?? ''), $x['timeStamp'], $x['blockNumber'], 'i', $x['value'] / 1e18, strtolower($x['from']));
        foreach ($this->built($me, $have) as $x) $add('eth:b:' . $x['blockNumber'], $x['timeStamp'], $x['blockNumber'], 'b', $x['blockReward'] / 1e18);
        uasort($new, function ($a, $b) { return $a['at'] - $b['at'] ?: strcmp($a['id'], $b['id']); });

        // Payments still waiting for an answer are looked at again too, in case the chain can settle them.
        $wait = $this->store->run("SELECT * FROM chain WHERE slot = ? AND status = 'ask' AND kind IN ('t', 'i') ORDER BY at DESC LIMIT 25", [$this->slot])->fetchAll();
        $mine = $this->others(); $senders = array_fill_keys(array_keys($mine), 'mine') + $this->senders(); $paid = $this->paid(array_merge(array_values($new), $wait), $senders, $mine + [$me => true]);

        // Prices first, so nothing is added without a value.
        $days = [];
        foreach ($new as $x) if ($x['kind'] !== 'd') $days[] = Engine::ukDay(gmdate('Y-m-d\TH:i:s\Z', $x['at']));
        if ($days) try { (new Prices($this->store, 20))->history('ETH', $days); } catch (Paused | PriceError $e) { /* the tracker looks missing prices up itself */ }

        return $this->store->atomic(function () use ($new, $wait, $senders, $paid) {
            $known = $this->store->run("SELECT kind, at, eth, income, status FROM chain WHERE slot = ? ORDER BY at, id", [$this->slot])->fetchAll();
            $txs = $this->store->txs(); $n = 0; $info = $this->info();
            foreach (array_merge(array_values($new), $wait) as $x) {
                [$status, $income, $why] = $this->judge($x, $known, $txs, $senders, isset($paid[$x['id']]));
                $day = Engine::ukDay(gmdate('Y-m-d\TH:i:s\Z', $x['at']));
                $reported = $this->store->reportedYears();
                if ($status === 'new' && $info['auto'] && in_array(Engine::taxYear($day), $reported, true)) { $status = 'ask'; $why = 'This falls in a tax year you\'ve already reported.'; }
                if ($status === 'new' && $info['auto']) { $this->store->put($this->tx($x, $income)); $status = 'added'; $n++; }
                if (isset($x['status'])) { $this->store->run('UPDATE chain SET status = ?, income = ?, why = ? WHERE id = ?', [$status, $income, $why, $x['id']]); continue; }
                $this->store->run('INSERT INTO chain (id, at, block, kind, eth, who, validator, status, income, why, slot) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$x['id'], $x['at'], $x['block'], $x['kind'], $x['eth'], $x['who'], $x['validator'], $status, $income, $why, $this->slot]);
                $known[] = ['kind' => $x['kind'], 'at' => $x['at'], 'eth' => $x['eth'], 'income' => $income, 'status' => $status];
            }
            return $n;
        });
    }

    /**
     * Which payments were for a block the validator made: id => true. The builder of a block pays whoever's validator proposed it,
     * straight or through a contract. Anything else that reaches the wallet in that same block is a tip for it as well.
     */
    private function paid(array $items, array $senders, array $mine): array
    {
        $miner = $payer = $ours = $out = [];
        foreach ($items as $x) {
            if ($x['kind'] === 'b') $ours[$x['block']] = true;
            if (($x['kind'] !== 't' && $x['kind'] !== 'i') || isset($senders[$x['who']])) continue;
            $b = $x['block'];
            $miner[$b] = $miner[$b] ?? strtolower($this->get(['module' => 'proxy', 'action' => 'eth_getBlockByNumber', 'tag' => '0x' . dechex((int)$b), 'boolean' => 'false'])['miner'] ?? '');
            // Etherscan names the contract as the sender, so ask who started the transaction.
            $payer[$x['id']] = $x['kind'] === 't' ? $x['who'] : strtolower($this->get(['module' => 'proxy', 'action' => 'eth_getTransactionByHash', 'txhash' => explode(':', $x['id'])[2]])['from'] ?? '');
            if ($miner[$b] !== '' && !isset($mine[$miner[$b]]) && $payer[$x['id']] === $miner[$b]) $ours[$b] = true;
        }
        foreach ($items as $x) if (isset($payer[$x['id']], $ours[$x['block']]) && $payer[$x['id']] !== '' && !isset($mine[$payer[$x['id']]])) $out[$x['id']] = true;
        return $out;
    }

    /** [status, how much of it is income, why]. Statuses: new, ask, added, no, deposit. */
    private function judge(array $x, array $known, array $txs, array $senders, bool $paid): array
    {
        if ($x['kind'] === 'd') return ['deposit', 0.0, ''];
        foreach ($txs as $t) if ($t['id'] === $x['id']) return $t['type'] === 'income' ? ['added', (float)$t['inQty'], ''] : ['no', 0.0, 'In your list as something other than income.'];
        if (($senders[$x['who']] ?? '') === 'mine') return ['no', 0.0, 'Moved from another of your staking wallets.'];
        // Payments added from here are told apart by their id. Two validators can easily be paid the same amount on the same day.
        foreach ($txs as $t) if ($t['type'] === 'income' && ($t['source'] ?? '') !== 'etherscan' && ($t['inAsset'] ?? '') === 'ETH' && abs(strtotime($t['date']) - $x['at']) < 2 * 86400 && abs($t['inQty'] - $x['eth']) < 0.005 * $x['eth'])
            return ['ask', $x['eth'], 'This looks like income that\'s already in your list.'];
        if ($x['kind'] === 'b') return ['new', $x['eth'], ''];
        if ($x['kind'] !== 'w') {
            $s = $senders[$x['who']] ?? null;
            if ($s === 'income' || ($s === null && $paid)) return ['new', $x['eth'], ''];
            if ($s === 'no') return ['no', 0.0, 'You said payments from this sender aren\'t income.'];
            return ['ask', $x['eth'], 'This doesn\'t match a block your validator made, so it may be ETH you sent in yourself.'];
        }
        // Is this what the validator earned, or the deposit coming back?
        $in = $most = $got = $back = 0.0;
        foreach ($known as $k) {
            if ($k['at'] > $x['at']) continue;
            if ($k['kind'] === 'd') { $in += $k['eth']; $most += $k['eth'] * self::TOP_YIELD * ($x['at'] - $k['at']) / 31557600; }
            if ($k['kind'] === 'w') { $got += $k['income']; $back += $k['eth'] - $k['income']; }
        }
        // Deposits made from another wallet can't be seen here. Then only the size can tell.
        if ($in <= 0) return $x['eth'] < 1 ? ['new', $x['eth'], ''] : ['ask', $x['eth'] >= 32 ? $x['eth'] - 32 * floor($x['eth'] / 32) : $x['eth'], 'This is large, so some or all of it may be a deposit coming back.'];
        if ($got + $x['eth'] <= $most) return ['new', $x['eth'], ''];
        $left = max(0.0, $in - $back);
        return ['ask', $x['eth'] > $left ? $x['eth'] - $left : 0.0, 'This is more than ' . qty(round($in, 2)) . ' ETH could have earned by then, so some or all of it is probably your deposit coming back.'];
    }

    private function tx(array $x, float $income): array
    {
        $note = self::KINDS[$x['kind']] . ($x['kind'] === 'w' ? ' ' . $x['validator'] : ($x['kind'] === 'b' ? ' ' . $x['block'] : '')) . ', from Etherscan' . (abs($income - $x['eth']) > 1e-9 ? '. ' . qty($x['eth']) . ' ETH arrived, the rest was deposit' : '');
        return ['id' => $x['id'], 'date' => gmdate('Y-m-d\TH:i:s.000\Z', $x['at']), 'type' => 'income', 'inAsset' => 'ETH', 'inQty' => $income, 'wallet' => $this->name(), 'note' => $note, 'source' => 'etherscan'];
    }

    // ---- what the page shows and does
    public function items(string $status): array { return $this->store->run('SELECT * FROM chain WHERE slot = ? AND status = ? ORDER BY at DESC, id', [$this->slot, $status])->fetchAll(); }
    public function count(string $status): int { return (int)$this->store->run('SELECT COUNT(*) FROM chain WHERE slot = ? AND status = ?', [$this->slot, $status])->fetchColumn(); }
    public function txsFor(array $items): array { return array_map(function ($x) { return $this->tx($x, (float)$x['income']); }, $items); }

    /** Adds what the first sync found, and turns on automatic adding. $ids are the rows that were on the page. */
    public function accept(array $ids): int
    {
        return $this->store->atomic(function () use ($ids) {
            $n = 0;
            foreach ($this->items('new') as $x) if (in_array($x['id'], $ids, true)) { $this->store->put($this->tx($x, (float)$x['income'])); $this->store->run("UPDATE chain SET status = 'added' WHERE id = ?", [$x['id']]); $n++; }
            if (!$this->count('new')) $this->save(['auto' => true]);
            return $n;
        });
    }
    /** Your answer for one unclear payment. $income is how much of it was income, 0 for none. */
    public function decide(string $id, float $income, bool $sender): bool
    {
        return $this->store->atomic(function () use ($id, $income, $sender) {
            $x = $this->store->run("SELECT * FROM chain WHERE id = ? AND slot = ? AND status = 'ask'", [$id, $this->slot])->fetch();
            if (!$x || $income < 0 || $income > $x['eth'] * 1.0000001) return false;
            $status = $income > 0 ? ($this->info()['auto'] ? 'added' : 'new') : 'no';
            if ($status === 'added') $this->store->put($this->tx($x, $income));
            $this->store->run("UPDATE chain SET status = ?, income = ?, why = '' WHERE id = ?", [$status, $income, $id]);
            if ($sender && $x['who'] !== '') $this->save(['senders' => [$x['who'] => $income > 0 ? 'income' : 'no'] + $this->info()['senders']]);
            return true;
        });
    }
}
