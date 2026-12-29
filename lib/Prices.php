<?php
/**
 * Prices. Today's come from CoinGecko, past days from Coinbase Exchange daily closes (CoinGecko as fallback, last 365 days only).
 * The chart also uses DefiLlama for days Coinbase never listed a coin. Those prices are kept apart and never used for tax.
 * Only coin names, token contracts and dates are ever sent, never amounts or your addresses.
 * Work is done in short slices: when time runs out or a service asks for a pause, Paused is thrown and the page calls again.
 */
class Paused extends Exception { public $wait; public function __construct(float $wait = 0) { parent::__construct('paused'); $this->wait = $wait; } }
class PriceError extends Exception {}

class Prices
{
    const IDS = ['BTC' => 'bitcoin', 'ETH' => 'ethereum', 'SOL' => 'solana', 'ADA' => 'cardano', 'XRP' => 'ripple', 'DOT' => 'polkadot', 'DOGE' => 'dogecoin', 'LTC' => 'litecoin', 'BCH' => 'bitcoin-cash', 'LINK' => 'chainlink', 'UNI' => 'uniswap', 'AVAX' => 'avalanche-2', 'MATIC' => 'matic-network', 'POL' => 'polygon-ecosystem-token', 'ATOM' => 'cosmos', 'ALGO' => 'algorand', 'XLM' => 'stellar', 'ETC' => 'ethereum-classic', 'FIL' => 'filecoin', 'AAVE' => 'aave', 'MKR' => 'maker', 'CRV' => 'curve-dao-token', 'SNX' => 'havven', 'COMP' => 'compound-governance-token', 'GRT' => 'the-graph', 'BAT' => 'basic-attention-token', 'USDT' => 'tether', 'USDC' => 'usd-coin', 'DAI' => 'dai', 'BNB' => 'binancecoin', 'TRX' => 'tron', 'NEAR' => 'near', 'ICP' => 'internet-computer', 'APT' => 'aptos', 'ARB' => 'arbitrum', 'OP' => 'optimism', 'SUI' => 'sui', 'SHIB' => 'shiba-inu', 'PEPE' => 'pepe', 'XMR' => 'monero', 'ZEC' => 'zcash', 'DASH' => 'dash', 'XTZ' => 'tezos', 'INJ' => 'injective-protocol', 'LDO' => 'lido-dao', 'RENDER' => 'render-token', 'TON' => 'the-open-network', 'HBAR' => 'hedera-hashgraph', 'VET' => 'vechain', 'SAND' => 'the-sandbox', 'MANA' => 'decentraland', 'AXS' => 'axie-infinity', 'APE' => 'apecoin', 'GNO' => 'gnosis', 'RPL' => 'rocket-pool', 'RETH' => 'rocket-pool-eth', 'STETH' => 'staked-ether', 'WBTC' => 'wrapped-bitcoin', 'WETH' => 'weth', 'CRO' => 'crypto-com-chain', 'QNT' => 'quant-network', 'NEXO' => 'nexo', 'KAS' => 'kaspa', 'TAO' => 'bittensor', 'JUP' => 'jupiter-exchange-solana', 'TIA' => 'celestia', 'SEI' => 'sei-network', 'HYPE' => 'hyperliquid', 'CEL' => 'celsius-degree-token', 'YLD' => 'yield-app',
        // CoinTracking adds a number to tickers that several coins share
        'YLD2' => 'yield-app', 'POL3' => 'polygon-ecosystem-token'];
    /** Shown at the top of every page, whether or not you hold them. */
    const HEADER = ['BTC', 'ETH', 'CRO'];
    /** Currencies amounts can be shown in besides pounds. Never used for records or tax. */
    const FX = ['usd', 'pln'];
    const CG = 'https://api.coingecko.com/api/v3';
    const CB = 'https://api.exchange.coinbase.com';
    const LL = 'https://coins.llama.fi';
    // Coins that replaced an older one 1:1: the old coin's id covers the days before the switch.
    const BEFORE = ['polygon-ecosystem-token' => ['id' => 'matic-network', 'until' => '2024-09-04']];
    private $store, $ids, $deadline, $today;

    public function __construct(Store $store, float $seconds = 12)
    {
        $this->store = $store; $this->ids = $store->get('ids', []); $this->deadline = microtime(true) + $seconds; $this->today = gmdate('Y-m-d');
    }
    public static function idFor(string $asset, array $ids): ?string { return $ids[$asset] ?? self::IDS[$asset] ?? null; }

    private function getJSON(string $url)
    {
        if (microtime(true) > $this->deadline) throw new Paused();
        $host = parse_url($url, PHP_URL_HOST);
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => 'portfolio-tracker', CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
            // XAMPP ships a certificate list next to Apache. Use it if php.ini doesn't point anywhere.
            foreach ([dirname(PHP_BINARY), dirname($_SERVER['DOCUMENT_ROOT'] ?? '') . '/apache/bin'] as $dir) if (is_file("$dir/curl-ca-bundle.crt")) { curl_setopt($c, CURLOPT_CAINFO, "$dir/curl-ca-bundle.crt"); break; }
        }
        $body = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); $no = curl_errno($c); $err = curl_error($c);
        unset($c);
        if ($body === false) throw new PriceError(in_array($no, [35, 51, 58, 60, 77], true) ? "Couldn't make a secure connection to $host. PHP's certificate list may be missing: check curl.cainfo in php.ini." : "Couldn't reach $host ($err).");
        if ($code === 429) throw new Paused(12);
        if ($code === 404 || $code === 400) return null;
        if ($code !== 200) throw new PriceError("$host answered with error $code. Try again later.");
        return json_decode($body, true);
    }
    /** Remembers what was already asked for, for a day, so nothing is requested twice. */
    private function asked(string $name): bool { return (bool)$this->store->run('SELECT 1 FROM lookups WHERE name = ? AND at > ?', [$name, time() - 86400])->fetchColumn(); }
    private function mark(string $name): void { $this->store->run('REPLACE INTO lookups VALUES (?, ?)', [$name, time()]); }

    public function live(array $assets): void
    {
        $assets = array_unique(array_merge($assets, self::HEADER)); $by = [];
        foreach ($assets as $a) if ($id = self::idFor($a, $this->ids)) $by[$id][] = $a;
        if ($by) {
            $j = $this->getJSON(self::CG . '/simple/price?ids=' . rawurlencode(implode(',', array_keys($by))) . '&vs_currencies=gbp,' . implode(',', self::FX) . '&include_24hr_change=true');
            if (!is_array($j) || !$j) throw new PriceError('The price service sent back no prices. Try again later.');
            // A coin left out of the answer keeps its last price, so remember when that price was from.
            // Exchange rates and changes in other currencies are only for display, so they're kept away from the pound prices everything else uses.
            $late = $this->store->get('liveLate', []); $fx = $this->store->get('fx', []); $chFx = $this->store->get('liveChFx', []); $before = $this->store->get('liveAt', 0);
            $this->store->atomic(function () use ($by, $j, &$late, $fx, $chFx, $before) {
                foreach ($by as $id => $list) foreach ($list as $a) {
                    if (!isset($j[$id]['gbp'])) { $late[$a] = $late[$a] ?? $before; continue; }
                    $this->store->run('REPLACE INTO live VALUES (?, ?, ?)', [$a, $j[$id]['gbp'], $j[$id]['gbp_24h_change'] ?? null]); unset($late[$a]);
                    foreach (self::FX as $c) $chFx[$a][$c] = $j[$id][$c . '_24h_change'] ?? null;
                }
                // The rate is one coin's price in each currency. The highest price is the least rounded. A currency left out keeps its last rate and date.
                foreach (self::FX as $c) {
                    $best = null;
                    foreach ($j as $q) if (($q['gbp'] ?? 0) > ($best['gbp'] ?? 0) && ($q[$c] ?? 0) > 0) $best = $q;
                    if ($best) $fx[$c] = ['rate' => $best[$c] / $best['gbp'], 'at' => time()];
                }
                $this->store->set('fx', $fx); $this->store->set('liveChFx', $chFx); $this->store->set('liveLate', $late); $this->store->set('liveAt', time());
            });
            return;
        }
        $this->store->set('liveAt', time());
    }
    /** The CoinGecko entry of an Ethereum token, or null if it isn't listed. */
    public function token(string $contract): ?array
    {
        $j = $this->getJSON(self::CG . '/coins/ethereum/contract/' . rawurlencode($contract));
        return isset($j['id'], $j['symbol']) ? ['id' => (string)$j['id'], 'symbol' => (string)$j['symbol']] : null;
    }
    public function search(string $q): array
    {
        $j = $this->getJSON(self::CG . '/search?query=' . rawurlencode($q));
        return array_slice($j['coins'] ?? [], 0, 8);
    }

    /** Today's close isn't final. Once the day is over, forget it so it's looked up again. */
    public function dropProvisional(): void
    {
        foreach (['prices', 'closes'] as $t) $this->store->run("DELETE FROM $t WHERE final = 0 AND day < ?", [$this->today]);
    }
    private function closes(string $product, array $days): ?array
    {
        if ($this->asked("none:$product")) return null;
        $have = $this->store->run('SELECT day, close FROM closes WHERE product = ?', [$product])->fetchAll(PDO::FETCH_KEY_PAIR);
        $want = array_values(array_filter(array_unique($days), function ($d) use ($have) { return !isset($have[$d]) && $d <= $this->today; }));
        sort($want);
        while ($want) {
            // Start a few days early so a day with no trades can use the previous close.
            $start = Engine::addDays($want[0], -4); $end = min(Engine::addDays($start, 290), $this->today);
            $want = array_values(array_filter($want, function ($d) use ($end) { return $d > $end; }));
            $key = "win:$product:$start:$end";
            if ($this->asked($key)) continue;
            $j = $this->getJSON(self::CB . "/products/$product/candles?granularity=86400&start={$start}T00:00:00Z&end={$end}T00:00:00Z");
            if ($j === null) { $this->mark("none:$product"); return null; }
            $this->store->atomic(function () use ($j, $product, $key, &$have) {
                foreach ($j as $c) {
                    $d = gmdate('Y-m-d', $c[0]); $have[$d] = $c[4];
                    $this->store->run('REPLACE INTO closes VALUES (?, ?, ?, ?)', [$product, $d, $c[4], (int)($d < $this->today)]);
                }
                $this->mark($key);
            });
            usleep(130000);
        }
        return $have;
    }
    private static function at(?array $s, string $day): ?float
    {
        for ($i = 0; $s && $i < 5; $i++) { $v = $s[Engine::addDays($day, -$i)] ?? null; if ($v !== null) return (float)$v; }
        return null;
    }

    /** Fills in the price of $asset on each of $days. $spread also keeps every other day that came back, for the chart. */
    public function history(string $asset, array $days, bool $spread = false): void
    {
        if ($asset === 'GBP') return;
        $P = $this->store->run('SELECT day, gbp FROM prices WHERE asset = ?', [$asset])->fetchAll(PDO::FETCH_KEY_PAIR);
        $left = function () use (&$P, $days) { return array_values(array_filter(array_unique($days), function ($d) use (&$P) { return !isset($P[$d]) && $d <= $this->today; })); };
        $put = function (array $vals) use (&$P, $asset) {
            $this->store->atomic(function () use ($vals, &$P, $asset) {
                foreach ($vals as $d => $v) if ($v !== null && !isset($P[$d])) { $P[$d] = $v; $this->store->run('REPLACE INTO prices VALUES (?, ?, ?, ?)', [$asset, $d, $v, (int)($d < $this->today)]); }
            });
        };
        $with = function (array $l, ?array $s) use ($spread) { return $spread && $s ? array_unique(array_merge($l, array_keys($s))) : $l; };
        if (!($l = $left())) return;
        if (Engine::isFiat($asset)) { $put($this->fiat($asset, $l)); return; }
        if (!preg_match('/^[A-Z0-9]{1,15}$/', $asset)) return;

        if ($s = $this->closes("$asset-GBP", $l)) { $v = []; foreach ($with($l, $s) as $d) $v[$d] = self::at($s, $d); $put($v); }
        if (!($l = $left())) return;
        if ($s = $this->closes("$asset-USD", $l)) {
            $all = $with($l, $s); $usd = $this->fiat('USD', $all); $v = [];
            foreach ($all as $d) { $c = self::at($s, $d); $v[$d] = $c !== null && isset($usd[$d]) ? $c * $usd[$d] : null; }
            $put($v);
        }
        if (in_array($asset, Engine::STABLE, true) && ($l = $left())) $put($this->fiat('USD', $l));
        if (in_array($asset, Engine::POUND_COINS, true) && ($l = $left())) $put(array_fill_keys($l, 1.0));

        $id = self::idFor($asset, $this->ids);
        if ($spread || !$id) return;
        $oldest = Engine::addDays($this->today, -364);
        foreach ($left() as $d) {
            if ($d < $oldest || $this->asked("cg:$id:$d")) continue;
            $j = $this->getJSON(self::CG . "/coins/$id/history?date=" . implode('-', array_reverse(explode('-', $d))) . '&localization=false');
            $this->mark("cg:$id:$d");
            $put([$d => $j['market_data']['current_price']['gbp'] ?? null]);
        }
    }
    /** Fills in chart-only prices for the $days that Coinbase couldn't price. Saved by CoinGecko id, away from the prices used for tax. */
    public function chartHistory(string $asset, array $days): void
    {
        $id = self::idFor($asset, $this->ids);
        if (!$id || Engine::isFiat($asset)) return;
        $have = $this->store->run('SELECT day, 1 FROM prices WHERE asset = ? UNION SELECT day, 1 FROM chart_prices WHERE id = ?', [$asset, $id])->fetchAll(PDO::FETCH_KEY_PAIR);
        // Today is left out: its close isn't known yet, and the chart uses the live price for it.
        $want = array_values(array_filter(array_unique($days), function ($d) use ($have) { return !isset($have[$d]) && $d < $this->today; }));
        sort($want); $old = self::BEFORE[$id] ?? null;
        while ($want) {
            $start = $want[0]; $end = min(Engine::addDays($start, 364), Engine::addDays($this->today, -1)); $from = $id;
            if ($old && $start < $old['until']) { $from = $old['id']; $end = min($end, Engine::addDays($old['until'], -1)); }
            $want = array_values(array_filter($want, function ($d) use ($end) { return $d > $end; }));
            $key = "llama:$from:$start:$end";
            if ($this->asked($key)) continue;
            // A day's close is the price at the following midnight.
            $n = (int)round((strtotime($end) - strtotime($start)) / 86400) + 1; $at = strtotime(Engine::addDays($start, 1) . ' 00:00:00 UTC');
            $j = $this->getJSON(self::LL . '/chart/' . rawurlencode("coingecko:$from") . "?start=$at&span=$n&period=1d"); $usd = [];
            foreach ($j['coins']["coingecko:$from"]['prices'] ?? [] as $p) {
                $d = gmdate('Y-m-d', (int)$p['timestamp'] - 43200);
                if ($d >= $start && $d <= $end && $p['price'] > 0) $usd[$d] = (float)$p['price'];
            }
            $rate = $usd ? $this->fiat('USD', array_keys($usd)) : [];
            $this->store->atomic(function () use ($usd, $rate, $id, $key) {
                foreach ($usd as $d => $v) if (isset($rate[$d])) $this->store->run('REPLACE INTO chart_prices VALUES (?, ?, ?)', [$id, $d, $v * $rate[$d]]);
                $this->mark($key);
            });
        }
    }
    /** Coinbase has no direct currency pairs, so currency rates come from the ratio of two Bitcoin prices. */
    private function fiat(string $ccy, array $days): array
    {
        $g = $this->closes('BTC-GBP', $days); $f = $this->closes("BTC-$ccy", $days); $out = [];
        foreach ($days as $d) { $a = self::at($g, $d); $b = self::at($f, $d); if ($a && $b) $out[$d] = $a / $b; }
        return $out;
    }
}
