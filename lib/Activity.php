<?php
/**
 * New transactions in your own Ethereum wallets, read from Etherscan. Each one becomes a question, and nothing is recorded until you answer it.
 * Everything in one transaction is kept together, with its network fee. Validator income stays with Staking and isn't asked about here.
 * Tokens nobody recognises and addresses made to look like yours are set aside as probable spam.
 */
class Activity
{
    const ANSWERS = ['reward' => 'Interest or reward (income)', 'move' => 'Moved between my own wallets or exchanges', 'deposit' => 'Paid into DeFi', 'withdraw' => 'Taken out of DeFi', 'swap' => 'Swapped one coin for another', 'spent' => 'Paid to someone else', 'fee' => 'Only a network fee', 'ignore' => 'Leave it out'];
    // Wrapped ETH is still ETH, so wrapping isn't a trade here.
    const TOKENS = ['0x27f6c8289550fce67f6b50bed1f519966afe5287' => 'TGBP', '0xc02aaa39b223fe8d0a0e5c4f27ead9083c756cc2' => 'ETH', '0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48' => 'USDC', '0xdac17f958d2ee523a2206206994597c13d831ec7' => 'USDT'];
    const WETH = '0xc02aaa39b223fe8d0a0e5c4f27ead9083c756cc2';
    const PAYERS = ['0x3ef3d8ba38ebe18db133cec108f4d14ce00dd9ae' => 'Merkl, which pays out Morpho\'s extra rewards']; // contracts that only hand out rewards
    const OVERLAP = 7200; // blocks read again each time, about a day
    private $store, $chain, $lookup;

    /** $url and $lookup are only changed by the tests. $lookup gives a token's CoinGecko entry, or null if it has none. */
    public function __construct(Store $store, string $url = Staking::API, ?callable $lookup = null)
    {
        $this->store = $store; $this->chain = new Staking($store, $url);
        $this->lookup = $lookup ?: function (string $c) { return (new Prices($this->store, 20))->token($c); };
        $store->db->exec('CREATE TABLE IF NOT EXISTS activity (hash TEXT PRIMARY KEY, at INTEGER NOT NULL, block INTEGER NOT NULL, status TEXT NOT NULL, suggest TEXT, why TEXT, answer TEXT, data TEXT NOT NULL)');
    }

    // ---- which wallets
    /** address => [name, since, block] */
    public function watched(): array { return (array)$this->store->get('watch', []); }
    public function state(): array { return (array)$this->store->get('watchState', []) + ['at' => 0, 'error' => '', 'errorSince' => 0]; }
    public function hasKey(): bool { return $this->chain->hasKey(); }
    public static function firstDay(string $today): string { return Engine::taxYear($today) . '-04-06'; }
    public function watch(string $address, string $name, string $since): bool
    {
        $a = strtolower($address);
        if (!preg_match('/^0x[0-9a-f]{40}$/', $a) || !preg_match('/^\d{4}-\d\d-\d\d$/', $since) || isset($this->watched()[$a])) return false;
        $this->store->set('watch', $this->watched() + [$a => ['name' => clip(trim($name), 40) ?: 'Ethereum wallet', 'since' => $since, 'block' => 0]]);
        return true;
    }
    /** Stops looking. What you've already answered stays. */
    public function stop(string $address): void
    {
        $this->store->atomic(function () use ($address) {
            $w = $this->watched(); unset($w[$address]); $this->store->set('watch', $w);
            foreach ($this->events("status <> 'done'") as $x) if (!array_filter($x['data']['moves'], function ($m) use ($w) { return isset($w[$m['from']]) || isset($w[$m['to']]); }) && !isset($w[$x['data']['from']])) $this->store->run('DELETE FROM activity WHERE hash = ?', [$x['hash']]);
        });
    }
    /** After records are replaced or wiped, read everything again. What the records already hold isn't asked about twice. */
    public function forget(): void
    {
        $this->store->run('DELETE FROM activity'); $w = $this->watched();
        foreach ($w as $a => $_) $w[$a]['block'] = 0;
        $this->store->set('watch', $w);
    }
    /** Your own addresses: the wallets here and the staking wallets. */
    private function own(): array
    {
        $out = array_map(function ($w) { return $w['name']; }, $this->watched());
        foreach (Staking::all($this->store) as $s) if (($a = $s->info()['address']) !== '') $out += [$a => $s->name()];
        return $out;
    }

    // ---- reading the chain
    /** Looks for new transactions. Returns how many are waiting for an answer. */
    public function sync(): int
    {
        $lock = fopen($this->store->dir . '/staking.lock', 'c'); // shared with Staking, because they share Etherscan's limits
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new StakingError('A sync is already running. Try again in a minute.');
        try {
            if (!$this->hasKey()) throw new StakingError('Add an Etherscan API key on the Staking wallet page first.');
            foreach ($this->watched() as $a => $w) $this->read((string)$a, $w);
            $late = $this->sort(); $this->store->set('watchState', ['at' => time(), 'error' => '', 'errorSince' => 0, 'late' => $late]);
            return $this->count('ask');
        } catch (StakingError $e) { $this->store->set('watchState', ['error' => $e->getMessage(), 'errorSince' => $this->state()['errorSince'] ?: time()] + $this->state()); throw $e; }
        finally { flock($lock, LOCK_UN); fclose($lock); }
    }
    private function read(string $me, array $w): void
    {
        $from = max(0, (int)$w['block'] - self::OVERLAP); $since = strtotime($w['since'] . ' 00:00:00 UTC') - 3600; // that day starts an hour earlier in summer
        $until = time() - Staking::SETTLE; $last = (int)$w['block']; $got = [];
        $lists = ['e' => $this->chain->rows('txlist', $me, $from), 'i' => $this->chain->rows('txlistinternal', $me, $from), 't' => $this->chain->rows('tokentx', $me, $from)];
        foreach ($lists as $kind => $rows) foreach ($rows as $x) {
            $h = strtolower((string)($x['hash'] ?? '')); $at = (int)$x['timeStamp']; $f = strtolower($x['from'] ?? ''); $to = strtolower($x['to'] ?? '');
            if (!preg_match('/^0x[0-9a-f]{64}$/', $h) || $at < $since || $at > $until) continue;
            $last = max($last, (int)$x['blockNumber']); $e = &$got[$h];
            $e = $e ?? ['at' => $at, 'block' => (int)$x['blockNumber'], 'from' => '', 'to' => '', 'fn' => '', 'failed' => false, 'fee' => 0.0, 'moves' => []];
            $bad = ($x['isError'] ?? '0') !== '0' || ($x['txreceipt_status'] ?? '1') === '0';
            if ($kind === 'e') {
                $e['from'] = $f; $e['to'] = $to; $e['failed'] = $bad; $e['fee'] = (float)$x['gasUsed'] * (float)$x['gasPrice'] / 1e18;
                $e['fn'] = preg_match('/^[A-Za-z0-9_]{1,60}(?=\()/', (string)($x['functionName'] ?? ''), $m) ? $m[0] : '';
            }
            if (!$bad && (float)$x['value'] > 0) {
                $c = $kind === 't' ? strtolower($x['contractAddress']) : 'ETH'; $dec = $kind === 't' ? min(36, max(0, (int)$x['tokenDecimal'])) : 18;
                // The same payment is listed for both sides, so it's kept under a name of its own. Etherscan doesn't number token payments.
                $e['moves'][implode('|', [$kind, $f, $to, $c, $x['value'], $x['traceId'] ?? ''])] = ['from' => $f, 'to' => $to, 'c' => $c, 'q' => (float)$x['value'] / 10 ** $dec, 'sym' => $kind === 't' ? clip((string)$x['tokenSymbol'], 24) : 'ETH'];
            }
            unset($e);
        }
        $this->store->atomic(function () use ($got, $me, $last) {
            $own = $this->own();
            foreach ($got as $h => $e) {
                $old = $this->store->run('SELECT status, data FROM activity WHERE hash = ?', [$h])->fetch();
                if ($old && $old['status'] === 'done') continue;
                if ($old) { $d = json_decode($old['data'], true); $e['moves'] += $d['moves']; if ($e['from'] === '') $e = ['from' => $d['from'], 'to' => $d['to'], 'fn' => $d['fn'], 'failed' => $d['failed'], 'fee' => $d['fee']] + $e; if (!empty($d['asked'])) $e['asked'] = true; }
                if (!$e['moves'] && !isset($own[$e['from']])) continue;
                $this->store->run('REPLACE INTO activity (hash, at, block, status, data) VALUES (?, ?, ?, ?, ?)', [$h, $e['at'], $e['block'], 'later', json_encode($e)]);
            }
            $w = $this->watched(); if (isset($w[$me])) { $w[$me]['block'] = $last; $this->store->set('watch', $w); }
        });
    }
    private function events(string $where, array $args = []): array
    {
        return array_map(function ($r) { $r['data'] = json_decode($r['data'], true); return $r; }, $this->store->run("SELECT * FROM activity WHERE $where ORDER BY at, hash", $args)->fetchAll());
    }

    /**
     * What a token is: ['t' => ticker, 'id' => CoinGecko entry], ['t' => null] if nobody lists it, or null if that couldn't be checked now.
     * 'of' is the coin a vault holds, when the token is a share in one. A token's own name is never trusted, because anyone can choose it.
     */
    private function token(string $c, bool $mine): ?array
    {
        if ($c === 'ETH') return ['t' => 'ETH'];
        if (isset(self::TOKENS[$c])) return ['t' => self::TOKENS[$c]];
        $all = (array)$this->store->get('tokens', []); $x = $all[$c] ?? null;
        if ($x && ($x['t'] !== null || $x['at'] > time() - 7 * 86400) && (!$mine || array_key_exists('of', $x))) return $x;
        if ($mine && !($x && array_key_exists('of', $x))) {
            $r = $this->chain->get(['module' => 'proxy', 'action' => 'eth_call', 'to' => $c, 'data' => '0x38d52e0f', 'tag' => 'latest'])[0]; // asset(), which vault shares answer
            $x = (array)$x + ['of' => preg_match('/^0x0{24}([0-9a-f]{40})$/i', $r, $m) ? '0x' . strtolower($m[1]) : null];
        }
        if (empty($x['of'])) {
            try { $g = ($this->lookup)($c); } catch (Paused | PriceError $e) { return null; }
            $t = $g && preg_match('/^[A-Z0-9]{1,14}$/', strtoupper($g['symbol'])) ? strtoupper($g['symbol']) : null; $ids = $this->store->get('ids', []);
            // Two coins can share a ticker. The later one gets a 2, so it can't take the other's price.
            if ($t !== null && (Engine::isFiat($t) || !in_array(Prices::idFor($t, $ids), [null, $g['id']], true) || in_array($t, array_column($all, 't'), true) && (Prices::idFor($t, $ids) !== $g['id']))) $t .= '2';
            $x = ['t' => $t, 'id' => $t === null ? null : $g['id']] + (array)$x;
        } else $x['t'] = null;
        $all = (array)$this->store->get('tokens', []); $all[$c] = ['at' => time()] + $x; $this->store->set('tokens', $all);
        return $all[$c];
    }

    // ---- making sense of it
    /** Works out every open question again, since a later look can know more. Returns how many couldn't be checked yet. */
    private function sort(): int
    {
        $open = $this->events("status <> 'done'"); $own = $this->own(); $late = 0;
        foreach ($open as $x) foreach ($x['data']['moves'] as $m) $this->token($m['c'], isset($own[$x['data']['from']])); // the slow part, outside the transaction
        $this->store->atomic(function () use ($open, $own, &$late) {
            $txs = $this->store->txs(); $chain = [];
            foreach ($this->store->run('SELECT id, status FROM chain') as $r) { $p = explode(':', $r['id']); if (isset($p[2]) && strpos($p[2], '0x') === 0) $chain[$p[2]][] = [$p[1], $r['status']]; }
            $staking = []; foreach (Staking::all($this->store) as $s) if ($s->ready()) $staking[$s->info()['address']] = true;
            $trust = $own; foreach ($this->events('1') as $x) if (isset($own[$x['data']['from']])) { $trust[$x['data']['to']] = ''; }
            $known = (array)$this->store->get('watchKnown', []); $trust += $known;
            foreach ($open as $x) {
                [$status, $suggest, $why] = $this->judge($x, $own, $txs, $chain[$x['hash']] ?? [], $staking, $trust, $known);
                if ($status === 'later') $late++;
                $day = Engine::ukDay(gmdate('Y-m-d\TH:i:s\Z', $x['at']));
                if ($status === 'ask' && in_array(Engine::taxYear($day), $this->store->reportedYears(), true)) { $suggest = null; $why = trim($why . ' This falls in a tax year you\'ve already reported.'); }
                if ($status === 'skip' || $status === 'have') $this->store->run("UPDATE activity SET status = 'done', answer = ?, why = ? WHERE hash = ?", [$status, $why, $x['hash']]);
                else $this->store->run('UPDATE activity SET status = ?, suggest = ?, why = ? WHERE hash = ?', [$status, $suggest, $why, $x['hash']]);
            }
        });
        return $late;
    }

    /** What came in and went out, added up per coin. Payments between your watched wallets cancel out. */
    public function sums(array $x): array
    {
        $own = $this->watched(); $net = $sym = $who = []; $inside = $all = []; $d = $x['data']; $mine = isset($own[$d['from']]) || isset($this->own()[$d['from']]); $late = false;
        foreach ($d['moves'] as $m) {
            $i = isset($own[$m['to']]); $o = isset($own[$m['from']]); if (!$i && !$o) continue;
            $all[] = $m;
            if ($i && $o) { $inside[] = $m; continue; }
            $net[$m['c']] = ($net[$m['c']] ?? 0) + ($i ? $m['q'] : -$m['q']); $sym[$m['c']] = $m['sym']; $who[$m['c']] = $i ? $m['from'] : $m['to'];
        }
        $r = ['in' => [], 'out' => [], 'odd' => [], 'share' => null, 'inside' => [], 'who' => [], 'mine' => $mine, 'fee' => isset($own[$d['from']]) ? $d['fee'] : 0.0, 'all' => $all];
        $cache = (array)$this->store->get('tokens', []);
        $of = function ($c) use ($cache) { return $c === 'ETH' ? ['t' => 'ETH'] : (isset(self::TOKENS[$c]) ? ['t' => self::TOKENS[$c]] : $cache[$c] ?? null); };
        foreach ($net as $c => $q) {
            $t = $of($c);
            if ($t === null) { $late = true; continue; }
            if (!empty($t['of'])) { if (abs($q) > 1e-15) $r['share'] = ['c' => $c, 'q' => $q, 'of' => $t['of'], 'sym' => $sym[$c]]; continue; }
            if ($t['t'] === null) { $r['odd'][] = ['q' => $q, 'sym' => $sym[$c]]; continue; }
            $s = $q > 0 ? 'in' : 'out'; $both[$t['t']] = ($both[$t['t']] ?? 0) + $q; $r['who'][$who[$c]] = $s;
        }
        foreach ($both ?? [] as $t => $q) if (abs($q) > 1e-12) $r[$q > 0 ? 'in' : 'out'][(string)$t] = abs($q);
        foreach ($inside as $m) if (($t = $of($m['c'])) && $t['t'] !== null) $r['inside'][$t['t']] = ($r['inside'][$t['t']] ?? 0) + $m['q'];
        $r['late'] = $late;
        return $r;
    }

    /** @return array [status, suggested answer or null, why] */
    private function judge(array $x, array $own, array $txs, array $chain, array $staking, array $trust, array $known): array
    {
        $d = $x['data']; $s = $this->sums($x); $mine = $s['mine']; $watched = $this->watched();
        foreach ($txs as $t) if (strpos($t['id'], 'act:' . $x['hash']) === 0) return ['have', null, 'Already in your list.'];
        if ($d['to'] === Staking::DEPOSIT) return ['skip', null, 'A validator deposit, which the Staking wallet page follows.'];
        $eth = array_filter($d['moves'], function ($m) { return $m['c'] !== 'ETH'; }) === [];
        if (!$mine && $eth) { foreach ($d['moves'] as $m) if (isset($staking[$m['to']])) return ['skip', null, 'A payment the Staking wallet page looks at.']; }
        if (!$s['all'] && !$s['fee']) return ['skip', null, 'Nothing moved in your wallets.'];
        if ($s['late']) return ['later', null, 'The coin couldn\'t be checked yet.'];
        if (!$mine && empty($d['asked'])) {
            if (!$s['in'] && !$s['out'] && !$s['inside'] && !$s['share']) return ['spam', null, 'No price service lists this token.'];
            foreach ($d['moves'] as $m) foreach ([$m['from'], $m['to']] as $a) if (!isset($trust[$a])) foreach ($trust as $b => $_) if (substr($a, 0, 6) === substr($b, 0, 6) && substr($a, -4) === substr($b, -4)) return ['spam', null, 'The other address imitates one you use.'];
            $tiny = true; foreach ($s['in'] + $s['out'] as $t => $q) if ($q >= ($t === 'ETH' ? 1e-5 : (in_array($t, array_merge(Engine::STABLE, Engine::POUND_COINS), true) ? 0.01 : 0))) $tiny = false;
            if ($tiny && ($s['in'] || $s['out'])) return ['spam', null, 'Too small to be a real payment.'];
        }
        $odd = $s['odd'] ? ' It also moved a token nobody lists, which is left out.' : '';
        if ($d['failed']) return ['ask', 'fee', 'This transaction failed, so only its fee was paid.'];
        if (!$s['in'] && !$s['out'] && !$s['share']) {
            if ($s['inside']) return ['ask', 'move', 'Both wallets are yours.'];
            if ($d['fn'] === 'approve') return ['ask', 'fee', 'You allowed an app to use one of your coins. No coins moved.'];
            return ['ask', 'fee', 'No coins you hold moved.' . $odd];
        }
        $wrap = $mine && $d['to'] === self::WETH && !array_diff(array_keys($s['in'] + $s['out']), ['ETH']);
        if ($wrap) return ['ask', 'fee', 'ETH was wrapped or unwrapped. It\'s still ETH.'];
        if ($chain) foreach ($chain as [, $st]) if (($st === 'added' || $st === 'new') && isset($s['in']['ETH'])) return ['ask', null, 'The Staking wallet page already counts the ETH in this one, so don\'t add it as income again.' . $odd];

        // Is it in the list already, from an exchange or another import?
        $at = $x['at']; $near = function (array $types, string $side, string $coin, float $q, int $lo, int $hi) use ($txs, $at) {
            foreach ($txs as $t) { $g = strtotime($t['date']) - $at; if (($t['source'] ?? '') !== 'wallet' && in_array($t['type'], $types, true) && ($t[$side . 'Asset'] ?? '') === $coin && $g >= $lo && $g <= $hi && abs($t[$side . 'Qty'] - $q) <= max(0.005 * $q, $coin === 'TGBP' ? 0.1 : 0)) return $t; }
            return null;
        };
        $say = function ($t) { return dmy(Engine::ukDay($t['date'])) . (($t['wallet'] ?? '') !== '' ? ', ' . $t['wallet'] : ''); }; $two = 2 * 86400;
        if ($s['share']) {
            if ($s['share']['q'] > 0 && count($s['out']) === 1) return ['ask', 'deposit', 'You paid into a vault and got shares in it.' . $odd];
            if ($s['share']['q'] < 0 && $s['in']) {
                $i = $this->interest($x);
                return ['ask', $i === null ? null : 'withdraw', $i === null ? 'You took this out of a vault, but it isn\'t known how much you paid in. Type how much of it is interest.' : 'You took this out of a vault. What came back above what you paid in is interest.' . $odd];
            }
        }
        if (count($s['in']) === 1 && count($s['out']) === 1) {
            $i = (string)key($s['in']);
            if ($t = $near(['trade'], 'in', $i, reset($s['in']), -$two, $two)) return ['ask', 'ignore', 'This looks like the trade already in your list on ' . $say($t) . '.'];
            return ['ask', 'swap', 'One coin went out and another came in.' . $odd];
        }
        $who = array_keys($s['who']); $o = $who[0] ?? ''; $ours = isset($own[$o]) && !isset($watched[$o]);
        if ($s['in'] && !$s['out']) {
            $i = (string)key($s['in']); $q = reset($s['in']);
            if ($t = $near(['income', 'gift_in', 'cashback'], 'in', $i, $q, -$two, $two)) return ['ask', 'ignore', 'This looks like the income already in your list on ' . $say($t) . '.'];
            if ($ours) return ['ask', 'move', 'It came from ' . $own[$o] . '.'];
            if (isset(self::PAYERS[$o])) return ['ask', 'reward', 'Paid by ' . self::PAYERS[$o] . '.' . $odd];
            if ($mine && stripos($d['fn'], 'claim') !== false) return ['ask', 'reward', 'You claimed this from a contract.' . $odd];
            if (!$mine && ($t = $near(['trade'], 'in', $i, $q, -$two, 3600))) return ['ask', 'move', 'You bought about this much on ' . $say($t) . ', so it looks like that arriving. The purchase already counts.'];
        }
        if ($s['out'] && !$s['in']) {
            $i = (string)key($s['out']);
            if ($ours) return ['ask', 'move', 'It went to ' . $own[$o] . '.'];
            if ($t = $near(['trade', 'spend'], 'out', $i, reset($s['out']), -3600, $two)) return ['ask', 'move', 'You sold about this much on ' . $say($t) . ', so it looks like you sent it there first.'];
        }
        if (isset($known[$o], $this->choices($x)[$known[$o]])) return ['ask', $known[$o], 'You gave this answer for the same address before.' . $odd];
        return ['ask', null, trim('It isn\'t clear what this was.' . $odd)];
    }

    /** What came out of a vault above your share of what you paid in, or null when earlier payments into it aren't known. */
    public function interest(array $x): ?float
    {
        $s = $this->sums($x);
        if (!$s['share'] || $s['share']['q'] >= 0 || count($s['in']) !== 1) return null;
        $paid = $shares = 0.0;
        foreach ($this->events('at < ? OR (at = ? AND hash < ?)', [$x['at'], $x['at'], $x['hash']]) as $y) {
            $e = $this->sums($y);
            if (($e['share']['c'] ?? '') !== $s['share']['c']) continue;
            $q = $e['share']['q'];
            if ($q > 0) { if (count($e['out']) !== 1) return null; $shares += $q; $paid += reset($e['out']); }
            elseif ($shares > 0) { $part = min(1.0, -$q / $shares); $paid -= $paid * $part; $shares += $q; }
        }
        $q = -$s['share']['q'];
        return $shares <= 0 || $q > $shares * 1.000001 ? null : max(0.0, reset($s['in']) - $paid * min(1.0, $q / $shares));
    }

    /** The answers that fit what moved. */
    public function choices(array $x): array
    {
        $s = $this->sums($x); $i = count($s['in']); $o = count($s['out']); $k = ['ignore'];
        if (!$i && !$o && $s['fee'] > 0 || $s['fee'] > 0 && $x['data']['to'] === self::WETH) $k[] = 'fee';
        if ($i && !$o) { $k[] = 'reward'; } if ($i || $o || $s['inside']) $k[] = 'move';
        if ($o === 1) $k[] = 'deposit'; if ($i === 1 && $s['mine'] && !isset(self::PAYERS[key($s['who'])])) $k[] = 'withdraw'; // you have to ask for it yourself
        if ($i === 1 && $o === 1) $k[] = 'swap'; if ($o && !$i) $k[] = 'spent';
        return array_intersect_key(self::ANSWERS, array_flip($k));
    }

    // ---- what the page shows and does
    public function items(string $status): array { return array_reverse($this->events('status = ?', [$status])); }
    public function count(string $status): int { return (int)$this->store->run('SELECT COUNT(*) FROM activity WHERE status = ?', [$status])->fetchColumn(); }

    /** The rows an answer adds to the transaction list. The fee goes on the first. */
    public function rows(array $x, string $answer, float $interest = 0.0): array
    {
        $s = $this->sums($x); $w = $this->watched(); $name = $w[$x['data']['from']]['name'] ?? '';
        foreach ($s['all'] as $m) $name = $name ?: ($w[$m['to']]['name'] ?? $w[$m['from']]['name'] ?? '');
        $rows = []; $add = function (string $type, array $t, string $note, bool $ok = false) use (&$rows, $x, $name) {
            $rows[] = ['id' => 'act:' . $x['hash'] . ($rows ? ':' . count($rows) : ''), 'date' => gmdate('Y-m-d\TH:i:s.000\Z', $x['at']), 'type' => $type, 'wallet' => $name, 'note' => $note, 'source' => 'wallet'] + $t + ($ok ? ['reviewed' => 1] : []);
        };
        $in = function ($c, $q) { return ['inAsset' => (string)$c, 'inQty' => $q]; }; $out = function ($c, $q) { return ['outAsset' => (string)$c, 'outQty' => $q]; };
        switch ($answer) {
            case 'reward': foreach ($s['in'] as $c => $q) $add('income', $in($c, $q), 'Interest or reward, claimed from DeFi'); break;
            case 'move':
                foreach ($s['in'] as $c => $q) $add('transfer', $in($c, $q), 'Arrived from my own wallet or exchange', true);
                foreach ($s['out'] as $c => $q) $add('transfer', $out($c, $q), 'Sent to my own wallet or exchange', true);
                if (!$rows) foreach ($s['inside'] as $c => $q) $add('transfer', $in($c, $q) + $out($c, $q), 'Between my own wallets', true);
                break;
            case 'deposit': foreach ($s['out'] as $c => $q) $add('transfer', $out($c, $q), 'Paid into DeFi, still mine', true); break;
            case 'withdraw':
                foreach ($s['in'] as $c => $q) { if ($q - $interest > 1e-12) $add('transfer', $in($c, $q - $interest), 'Taken out of DeFi, what I had paid in', true); if ($interest > 0) $add('income', $in($c, $interest), 'Interest, taken out of DeFi'); }
                break;
            case 'swap': $add('trade', $in(key($s['in']), reset($s['in'])) + $out(key($s['out']), reset($s['out'])), 'Swapped in my own wallet'); break;
            case 'spent': foreach ($s['out'] as $c => $q) $add('spend', $out($c, $q), 'Paid from my own wallet'); break;
            case 'fee': if ($s['fee'] > 0) $add('spend', $out('ETH', $s['fee']), 'Network fee'); return $rows;
        }
        if ($rows && $s['fee'] > 0) $rows[0] += ['feeAsset' => 'ETH', 'feeQty' => $s['fee']];
        return $rows;
    }
    /** Saves your answer. Returns how many rows it added, or null if it can't be used. */
    public function answer(string $hash, string $answer, ?float $interest = null): ?int
    {
        return $this->store->atomic(function () use ($hash, $answer, $interest) {
            $x = $this->events("hash = ? AND status = 'ask'", [$hash])[0] ?? null;
            if (!$x || !isset($this->choices($x)[$answer])) return null;
            $s = $this->sums($x);
            if ($answer === 'withdraw') { $interest = $interest ?? $this->interest($x); if ($interest === null || $interest < 0 || $interest > reset($s['in']) * 1.0000001) return null; $interest = min($interest, reset($s['in'])); }
            $like = 'eth:_:' . $hash . '%';
            // Income the staking sync already added can't be added again, and what's settled here isn't asked there.
            if (isset($s['in']['ETH']) && $answer !== 'ignore') {
                if ($this->store->run("SELECT 1 FROM chain WHERE id LIKE ? AND status IN ('added', 'new')", [$like])->fetchColumn() && in_array($answer, ['reward', 'withdraw', 'swap'], true)) return null;
                $this->store->run("UPDATE chain SET status = 'no', income = 0, why = 'Answered under New transactions.' WHERE id LIKE ? AND status = 'ask'", [$like]);
            }
            $rows = $this->rows($x, $answer, (float)$interest); $ids = $this->store->get('ids', []); $tokens = array_column(array_filter((array)$this->store->get('tokens', []), function ($k) { return $k['t'] !== null; }), 'id', 't');
            foreach ($rows as $t) {
                $this->store->put($t);
                foreach (['inAsset', 'outAsset'] as $k) if (isset($t[$k], $tokens[$t[$k]]) && Prices::idFor($t[$k], $ids) === null) $ids[$t[$k]] = $tokens[$t[$k]];
            }
            $this->store->set('ids', $ids);
            $this->store->run("UPDATE activity SET status = 'done', answer = ? WHERE hash = ?", [$answer, $hash]);
            if (in_array($answer, ['reward', 'move', 'spent'], true) && count($s['who']) === 1 && !isset(self::PAYERS[key($s['who'])])) $this->store->set('watchKnown', [key($s['who']) => $answer] + (array)$this->store->get('watchKnown', []));
            return count($rows);
        });
    }
    /** Takes back an answer with everything it added, or brings back something set aside as spam. */
    public function again(string $hash): bool
    {
        return $this->store->atomic(function () use ($hash) {
            $x = $this->events("hash = ? AND (status = 'spam' OR (status = 'done' AND answer <> 'skip'))", [$hash])[0] ?? null;
            if (!$x) return false;
            $this->store->run('DELETE FROM txs WHERE id = ? OR id LIKE ?', ['act:' . $hash, 'act:' . $hash . ':%']);
            $this->store->run("UPDATE activity SET status = 'ask', answer = NULL, data = ? WHERE hash = ?", [json_encode(['asked' => true] + $x['data']), $hash]);
            return true;
        });
    }
}
