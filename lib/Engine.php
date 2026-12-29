<?php
/**
 * UK share-pooling engine. No database, no network.
 * Matching order (HMRC CRYPTO22200 onwards): same day, then acquisitions in the next 30 days, then the section 104 pool.
 */
class Engine
{
    const FIAT = ['GBP', 'USD', 'EUR', 'CHF', 'CAD', 'AUD', 'JPY', 'PLN', 'SEK', 'NOK', 'DKK', 'NZD'];
    const STABLE = ['USDT', 'USDC', 'DAI', 'BUSD', 'TUSD', 'USDP', 'PYUSD'];
    const POUND_COINS = ['TGBP']; // pegged to the pound, and coins for tax like any other stablecoin
    const EPS = 1e-9;
    const LAST_CONFIRMED = 2026;
    // Individual allowance and [lower, higher] rates. 2024 has a mid-year change on 30 October 2024.
    const TAX = [
        2017 => ['aea' => 11300, 'rates' => [10, 20]], 2018 => ['aea' => 11700, 'rates' => [10, 20]],
        2019 => ['aea' => 12000, 'rates' => [10, 20]], 2020 => ['aea' => 12300, 'rates' => [10, 20]],
        2021 => ['aea' => 12300, 'rates' => [10, 20]], 2022 => ['aea' => 12300, 'rates' => [10, 20]],
        2023 => ['aea' => 6000, 'rates' => [10, 20]],
        2024 => ['aea' => 3000, 'rates' => [18, 24], 'before' => ['date' => '2024-10-30', 'rates' => [10, 20]]],
        2025 => ['aea' => 3000, 'rates' => [18, 24]], 2026 => ['aea' => 3000, 'rates' => [18, 24]],
    ];

    public static function isFiat($a): bool { return in_array($a, self::FIAT, true); }

    public static function taxRules(int $y): array
    {
        if (isset(self::TAX[$y])) return self::TAX[$y];
        return self::TAX[$y > self::LAST_CONFIRMED ? self::LAST_CONFIRMED : 2017] + ['unconfirmed' => true];
    }

    public static function ukDay(string $iso): string
    {
        static $cache = [], $tz = null;
        $tz = $tz ?: new DateTimeZone('Europe/London');
        return $cache[$iso] ?? ($cache[$iso] = (new DateTimeImmutable($iso, new DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d'));
    }
    public static function addDays(string $day, int $n): string { return gmdate('Y-m-d', strtotime($day . ' 00:00:00 UTC') + $n * 86400); }
    public static function taxYear(string $day): int { $y = (int)substr($day, 0, 4); return substr($day, 5) >= '04-06' ? $y : $y - 1; }
    public static function taxYearLabel(int $y): string { return $y . '/' . str_pad((string)(($y + 1) % 100), 2, '0', STR_PAD_LEFT); }

    private static function gbp(callable $priceOn, string $asset, float $qty, string $day): ?float
    {
        if ($asset === 'GBP') return $qty;
        $p = $priceOn($asset, $day);
        return $p === null ? null : $p * $qty;
    }

    /** ['v' => pounds] or ['missing' => assets whose price would settle it] */
    private static function value(array $tx, string $day, callable $priceOn): array
    {
        if (isset($tx['valueGbp'])) return ['v' => (float)$tx['valueGbp']];
        $sides = [];
        if (!empty($tx['inAsset'])) $sides[] = [$tx['inAsset'], $tx['inQty']];
        if (!empty($tx['outAsset'])) $sides[] = [$tx['outAsset'], $tx['outQty']];
        if (!empty($tx['valueFx'])) $sides[] = [$tx['valueFx']['ccy'], $tx['valueFx']['amount']];
        // If cash changed hands, that amount is the value, never the coin's market price. Otherwise use either coin.
        $cash = array_values(array_filter($sides, function ($s) { return self::isFiat($s[0]); }));
        if ($cash) $sides = $cash;
        $rank = function ($a) { return $a === 'GBP' ? 0 : (self::isFiat($a) ? 1 : (in_array($a, self::STABLE, true) || in_array($a, self::POUND_COINS, true) ? 2 : 3)); }; // stablecoins are the steadier measure
        usort($sides, function ($a, $b) use ($rank) { return $rank($a[0]) - $rank($b[0]); });
        foreach ($sides as $s) {
            $v = self::gbp($priceOn, $s[0], (float)$s[1], $day);
            if ($v !== null) return ['v' => $v];
        }
        return ['missing' => array_column($sides, 0)];
    }

    private static function fee(array $tx, string $day, callable $priceOn): array
    {
        if (empty($tx['feeAsset']) || !(($tx['feeQty'] ?? 0) > 0)) return ['v' => 0.0];
        if (isset($tx['feeGbp'])) return ['v' => (float)$tx['feeGbp']];
        $v = self::gbp($priceOn, $tx['feeAsset'], (float)$tx['feeQty'], $day);
        $fx = $tx['feeFx'] ?? null;
        if ($v === null && $fx) $v = self::gbp($priceOn, $fx['ccy'], (float)$fx['amount'], $day);
        if ($v === null) {
            // No market price, but the trade itself says what the coin was worth.
            foreach (['in', 'out'] as $s) if (($tx[$s . 'Asset'] ?? '') === $tx['feeAsset'] && ($tx[$s . 'Qty'] ?? 0) > 0) {
                $t = self::value($tx, $day, $priceOn)['v'] ?? null;
                if ($t !== null) { $v = $t / $tx[$s . 'Qty'] * $tx['feeQty']; break; }
            }
        }
        return $v === null ? ['missing' => array_merge([$tx['feeAsset']], $fx ? [$fx['ccy']] : [])] : ['v' => $v];
    }

    /** The value compute() would use, or null if it can't be priced yet. */
    public static function valueOf(array $tx, callable $priceOn): ?float { return self::value($tx, self::ukDay($tx['date']), $priceOn)['v'] ?? null; }

    public static function compute(array $txs, ?callable $priceOn = null): array
    {
        $priceOn = $priceOn ?: function () { return null; };
        $assets = $issues = $needs = $income = $gone = [];
        $bucket = function (string $a, string $d) use (&$assets) {
            if (!isset($assets[$a][$d])) $assets[$a][$d] = ['aq' => 0.0, 'ac' => 0.0, 'dq' => 0.0, 'dp' => 0.0, 'df' => 0.0, 'txs' => []];
        };
        $acquire = function ($a, $d, $qty, $cost, $id) use (&$assets, $bucket) {
            $bucket($a, $d);
            $assets[$a][$d]['aq'] += $qty; $assets[$a][$d]['ac'] += $cost; $assets[$a][$d]['txs'][] = $id;
        };
        $dispose = function ($a, $d, $qty, $proceeds, $fees, $id) use (&$assets, $bucket) {
            $bucket($a, $d);
            $assets[$a][$d]['dq'] += $qty; $assets[$a][$d]['dp'] += $proceeds; $assets[$a][$d]['df'] += $fees; $assets[$a][$d]['txs'][] = $id;
        };

        foreach ($txs as $tx) {
            if ($tx['type'] === 'cash') continue;
            $day = self::ukDay($tx['date']);
            if ($tx['type'] === 'unclaimed') {
                // Losing coins isn't a disposal until HMRC accepts a claim, so they leave what you hold but stay in the tax pool.
                $a = $tx['outAsset']; $bucket($a, $day); $gone[$a][$day] = ($gone[$a][$day] ?? 0.0) + $tx['outQty'];
                continue;
            }
            $f = self::fee($tx, $day, $priceOn);
            if (isset($f['missing'])) $needs[] = ['txId' => $tx['id'], 'day' => $day, 'assets' => $f['missing'], 'what' => 'fee'];
            $feeV = $f['v'] ?? 0.0;
            $cryptoIn = !empty($tx['inAsset']) && !self::isFiat($tx['inAsset']) && $tx['inQty'] > 0;
            $cryptoOut = !empty($tx['outAsset']) && !self::isFiat($tx['outAsset']) && $tx['outQty'] > 0;
            if ($tx['type'] !== 'transfer') {
                $v = self::value($tx, $day, $priceOn);
                if (isset($v['missing'])) $needs[] = ['txId' => $tx['id'], 'day' => $day, 'assets' => $v['missing'], 'what' => 'value'];
                $val = $v['v'] ?? 0.0;
                if ($tx['type'] === 'income' && $cryptoIn) {
                    $income[] = ['day' => $day, 'asset' => $tx['inAsset'], 'qty' => $tx['inQty'], 'value' => $val, 'txId' => $tx['id']];
                    $acquire($tx['inAsset'], $day, $tx['inQty'], $val, $tx['id']);
                } else {
                    // The fee is claimed once: against the disposal if there is one, otherwise added to the purchase cost.
                    if ($cryptoOut) $dispose($tx['outAsset'], $day, $tx['outQty'], $val, $feeV, $tx['id']);
                    if ($cryptoIn) $acquire($tx['inAsset'], $day, $tx['inQty'], $val + ($cryptoOut ? 0 : $feeV), $tx['id']);
                }
            }
            // A fee paid in a coin is itself a disposal of that coin at market value (CRYPTO22280).
            if (!empty($tx['feeAsset']) && !self::isFiat($tx['feeAsset']) && ($tx['feeQty'] ?? 0) > 0) $dispose($tx['feeAsset'], $day, $tx['feeQty'], $feeV, 0, $tx['id']);
        }

        $disposals = $holdings = $timeline = $unclaimed = [];
        foreach ($assets as $asset => $days) {
            $asset = (string)$asset;
            ksort($days, SORT_STRING);
            $keys = array_keys($days);
            $st = [];
            foreach ($days as $d => $b) {
                $same = min($b['aq'], $b['dq']);
                $st[$d] = ['a' => $b['aq'] - $same, 'd' => $b['dq'] - $same, 'm' => []];
                if ($same > 0) $st[$d]['m'][] = ['rule' => 'same-day', 'qty' => $same, 'cost' => $b['ac'] * $same / $b['aq'], 'date' => $d];
            }
            foreach ($keys as $i => $d) {
                if (!($st[$d]['d'] > 0)) continue;
                $limit = self::addDays($d, 30);
                for ($j = $i + 1; $j < count($keys); $j++) {
                    $a = $keys[$j];
                    if ($a > $limit || !($st[$d]['d'] > 0)) break;
                    $q = min($st[$d]['d'], $st[$a]['a']);
                    if (!($q > 0)) continue;
                    $st[$d]['m'][] = ['rule' => '30-day', 'qty' => $q, 'cost' => $days[$a]['ac'] * $q / $days[$a]['aq'], 'date' => $a];
                    $st[$d]['d'] -= $q; $st[$a]['a'] -= $q;
                }
            }
            $pq = $pc = $bal = $g = 0.0;
            foreach ($days as $d => $b) {
                $s = $st[$d];
                $tol = self::EPS * max(1e-3, $b['dq'], $pq);
                if ($s['a'] > 0) { $pq += $s['a']; $pc += $b['ac'] * $s['a'] / $b['aq']; }
                $short = 0.0;
                if ($s['d'] > $tol) {
                    $q = min($s['d'], $pq);
                    if ($q > 0) { $c = $pc * $q / $pq; $s['m'][] = ['rule' => 'pool', 'qty' => $q, 'cost' => $c]; $pq -= $q; $pc -= $c; }
                    $short = $s['d'] - $q;
                    if ($short > $tol) {
                        $s['m'][] = ['rule' => 'missing', 'qty' => $short, 'cost' => 0.0];
                        $issues[] = ['kind' => 'missing-history', 'asset' => $asset, 'day' => $d, 'qty' => $short, 'txIds' => $b['txs']];
                    } else $short = 0.0;
                }
                if ($pq <= $tol) $pq = $pc = 0.0;
                $bal += $b['aq'] - $b['dq'] + $short;
                if (abs($bal) <= $tol) $bal = 0.0;
                $g += $gone[$asset][$d] ?? 0.0;
                $timeline[$asset][] = ['day' => $d, 'qty' => max(0.0, $bal - $g), 'cost' => $pq > 0 ? $pc * max(0.0, 1 - $g / $pq) : 0.0];
                if ($b['dq'] > 0) {
                    $cost = array_sum(array_column($s['m'], 'cost'));
                    $disposals[] = ['asset' => $asset, 'day' => $d, 'taxYear' => self::taxYear($d), 'qty' => $b['dq'], 'proceeds' => $b['dp'], 'cost' => $cost,
                        'fees' => $b['df'], 'gain' => $b['dp'] - $cost - $b['df'], 'matches' => $s['m'], 'missing' => $short, 'txIds' => $b['txs']];
                }
            }
            $left = $pq - $g;
            if ($left > self::EPS * max(1e-3, $pq)) $holdings[$asset] = ['asset' => $asset, 'qty' => $left, 'cost' => $pc * $left / $pq];
            if ($g > 0 && $pq > 0) $unclaimed[$asset] = ['asset' => $asset, 'qty' => min($g, $pq), 'cost' => $pc * min($g, $pq) / $pq];
        }
        usort($disposals, function ($a, $b) { return strcmp($a['day'], $b['day']) ?: strcmp($a['asset'], $b['asset']); });
        return ['holdings' => $holdings, 'unclaimed' => $unclaimed, 'disposals' => $disposals, 'income' => $income, 'issues' => $issues, 'needs' => $needs,
            'timeline' => $timeline, 'transferIssues' => self::unmatchedTransfers($txs)];
    }

    /** Transfers with no matching other side usually mean a wallet hasn't been imported. */
    private static function unmatchedTransfers(array $txs): array
    {
        $outs = $bad = [];
        foreach ($txs as $t) if ($t['type'] === 'transfer' && !empty($t['outAsset']) && empty($t['inAsset'])) $outs[] = ['t' => $t, 'used' => false];
        foreach ($txs as $t) {
            if ($t['type'] !== 'transfer' || empty($t['inAsset']) || !empty($t['outAsset']) || !empty($t['reviewed'])) continue;
            $best = null; $gap = INF;
            foreach ($outs as $i => $o) {
                $u = $o['t'];
                if ($o['used'] || $u['outAsset'] !== $t['inAsset'] || abs(strtotime($u['date']) - strtotime($t['date'])) > 172800) continue;
                if ($t['inQty'] > $u['outQty'] * 1.0001 || $t['inQty'] < $u['outQty'] * 0.95) continue;
                $g = abs($u['outQty'] - $t['inQty']);
                if ($g < $gap) { $gap = $g; $best = $i; }
            }
            if ($best !== null) $outs[$best]['used'] = true; else $bad[] = $t;
        }
        foreach ($outs as $o) if (!$o['used'] && empty($o['t']['reviewed'])) $bad[] = $o['t'];
        return $bad;
    }

    public static function yearSummary(array $r, int $y, string $band = 'higher'): array
    {
        $ds = array_values(array_filter($r['disposals'], function ($d) use ($y) { return $d['taxYear'] === $y; }));
        $rules = self::taxRules($y); $i = $band === 'basic' ? 0 : 1;
        $gains = $losses = $early = $proceeds = $costs = $income = 0.0;
        foreach ($ds as $d) {
            $g = max(0.0, $d['gain']);
            $gains += $g; $losses += max(0.0, -$d['gain']); $proceeds += $d['proceeds']; $costs += $d['cost'] + $d['fees'];
            if (isset($rules['before']) && $d['day'] < $rules['before']['date']) $early += $g;
        }
        foreach ($r['income'] as $x) if (self::taxYear($x['day']) === $y) $income += $x['value'];
        $net = $gains - $losses; $taxable = max(0.0, $net - $rules['aea']);
        if (isset($rules['before'])) {
            // Losses and the allowance go against the later, higher-rate gains first.
            $relief = $losses + $rules['aea']; $late = $gains - $early;
            $tax = max(0.0, $late - $relief) * $rules['rates'][$i] / 100 + max(0.0, $early - max(0.0, $relief - $late)) * $rules['before']['rates'][$i] / 100;
        } else $tax = $taxable * $rules['rates'][$i] / 100;
        // HMRC wants the pages filled in when gains before losses beat the allowance, or sales beat this limit (SA108 notes, CG20220).
        $limit = $y >= 2023 ? 50000 : $rules['aea'] * 4;
        return ['year' => $y, 'count' => count($ds), 'proceeds' => $proceeds, 'costs' => $costs, 'gains' => $gains, 'losses' => $losses, 'net' => $net,
            'aea' => $rules['aea'], 'allowanceLeft' => max(0.0, $rules['aea'] - max(0.0, $net)), 'taxable' => $taxable, 'tax' => $tax, 'rules' => $rules,
            'reportLimit' => $limit, 'mustReport' => $gains > $rules['aea'] || $proceeds > $limit, 'income' => $income, 'disposals' => $ds];
    }
}
