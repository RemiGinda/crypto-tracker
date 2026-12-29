<?php
/**
 * Coinbase statement CSV. Importers::coinbase() reads the rows; this decides what is new.
 *
 * Every row ends up in exactly one list:
 *   txs   new, added when you press Import
 *   check could be new or could already be recorded; added only if ticked
 *   have  already recorded (Coinbase lists each part-fill, the older records hold one row per order)
 *   diff  already recorded, but the cost in the file is different
 *   moves coins sent out of or into Coinbase; shown, never added
 *   interest, quiet  pounds only, not crypto
 *   hand  can't be read safely, add by hand
 */
class Coinbase
{
    const DOLLARS = ['USD', 'USDC', 'USDT'];

    /** $stored is every transaction already saved. */
    public static function read(array $rows, array $stored): array
    {
        $in = Importers::coinbase($rows); $line = $in['lines'];
        $out = ['txs' => [], 'check' => [], 'have' => [], 'diff' => [], 'moves' => [], 'interest' => [], 'quiet' => [], 'hand' => [], 'kinds' => [], 'until' => null, 'source' => 'Coinbase', 'earned' => []];
        $ids = array_column($stored, null, 'id'); $rest = [];
        // Older Coinbase trades came through CoinTracking, without Coinbase's own ids. They cover everything up to the last one.
        foreach ($stored as $t) if (($t['source'] ?? '') === 'cointracking' && stripos($t['wallet'] ?? '', 'coinbase') !== false) $out['until'] = max($out['until'] ?? '', $t['date']);
        $last = $out['until'] === null ? '' : Engine::ukDay($out['until']);

        foreach ($in['skipped'] as $s) $out[preg_match('/no tax effect|already imported/', $s['reason']) ? 'quiet' : 'hand'][] = $s;
        foreach ($in['txs'] as $t) {
            // Notes can carry part of a bank account number. Don't store it.
            $t['note'] = trim(preg_replace('/\s*\([\d-]+:\*+\d+\)/', '', $t['note']));
            $put = function ($list, $why) use (&$out, $line, $t) { $out[$list][] = ['row' => $line[$t['id']], 'reason' => $why]; };
            if (isset($ids[$t['id']])) { $put('have', 'Imported before'); unset($ids[$t['id']]); }
            elseif ($t['type'] === 'cash' && isset($t['inAsset'], $t['valueFx'])) {
                $y = Engine::taxYear(Engine::ukDay($t['date'])); $a = $t['inAsset'];
                $out['earned'][$y][$a] = ($out['earned'][$y][$a] ?? 0) + $t['inQty']; $put('interest', 'Interest on cash');
            } elseif ($t['type'] === 'cash') $put('quiet', 'Ordinary money moved in or out, no tax effect');
            else $rest[] = $t;
        }
        usort($rest, function ($x, $y) { return strcmp($x['date'], $y['date']); });
        $match = self::match($rest, $ids);

        foreach ($rest as $i => $t) {
            $put = function ($list, $why) use (&$out, $line, $t) { $out[$list][] = ['row' => $line[$t['id']], 'reason' => $why]; };
            $ask = function ($why) use (&$out, $t) { $out['check'][] = ['tx' => $t, 'reason' => $why]; };
            if (isset($match[$i])) {
                [$m, $n, $exact, $paid, $was] = $match[$i]; $say = ($n > 1 ? "One of $n parts of " : 'Same as ') . self::say($m);
                if (!$exact) $ask(($n > 1 ? "One of $n parts that together look like " : 'Looks like ') . self::say($m) . ', but the amounts differ a little');
                elseif ($paid !== null && abs($paid - $was) > max(1.0, $was * 0.001)) $put('diff', $say . '. With fees that is ' . self::text($paid) . ' here and ' . self::text($was) . ' in your records');
                else $put('have', $say);
            } elseif ($t['type'] === 'transfer') {
                if (isset($t['inAsset']) && preg_match('/^Received .*? from (?!an? external)(.+)$/i', $t['note'], $m) && !preg_match('/0x[0-9a-f]{6}|\b(bc1|[13])[a-z0-9]{20}/i', $m[1])) $put('hand', 'Came from "' . $m[1] . '", not a wallet address, so it may be a payout rather than your own coins moving. Check it isn\'t already counted before adding it by hand');
                else $put('moves', (isset($t['inAsset']) ? 'Received into Coinbase, ' . qty($t['inQty']) . ' ' . $t['inAsset'] : 'Sent out of Coinbase, ' . qty($t['outQty']) . ' ' . $t['outAsset']) . ' on ' . dmy(Engine::ukDay($t['date'])));
            } elseif ($last !== '' && Engine::ukDay($t['date']) <= $last) $ask('From a period you already have on record, but no matching transaction was found');
            elseif (in_array('USD', [$t['inAsset'] ?? '', $t['outAsset'] ?? ''], true)) $ask('Uses real US dollars, but your settings may count USD as a stablecoin');
            else $out['txs'][] = $t;
        }
        krsort($out['earned']);
        return $out;
    }

    /** Pounds that changed hands, fee included, or null if the trade wasn't in pounds. */
    private static function money(array $t): ?float
    {
        $fee = ($t['feeQty'] ?? 0) > 0 ? (($t['feeAsset'] ?? '') === 'GBP' ? $t['feeQty'] : null) : 0.0;
        if ($fee === null) return null;
        if (($t['outAsset'] ?? '') === 'GBP') return $t['outQty'] + $fee;
        return ($t['inAsset'] ?? '') === 'GBP' ? $t['inQty'] - $fee : null;
    }

    /**
     * Finds the saved transaction behind each row. Rows are tried one by one, as the parts of one order (gaps under ten minutes)
     * and as whole days. Best fit first, and each row and each saved transaction is used once.
     * Returns row number => [saved transaction, parts, exact, paid in the file, paid in the records].
     */
    private static function match(array $rest, array $stored): array
    {
        $groups = $runs = $days = $seen = [];
        foreach ($rest as $i => $t) {
            $k = $t['type'] . '|' . self::side($t, 'in') . '|' . self::side($t, 'out'); $at = strtotime($t['date']);
            $groups[] = [$i];
            if (isset($seen[$k]) && $at - $seen[$k][1] <= 600) $n = $seen[$k][0]; else $n = count($runs);
            $runs[$n][] = $i; $seen[$k] = [$n, $at];
            $days[$k . '|' . Engine::ukDay($t['date'])][] = $i;
        }
        foreach (array_merge($runs, array_values($days)) as $g) if (count($g) > 1) $groups[] = $g;

        $cand = [];
        foreach ($stored as $id => $s) {
            // A staking wallet can have any name, even one with Coinbase in it.
            if (($s['wallet'] ?? '') !== '' && (stripos($s['wallet'], 'coinbase') === false || in_array($s['source'] ?? '', ['etherscan', 'wallet'], true)) && ($s['source'] ?? '') !== 'manual') continue;
            $at = strtotime($s['date']);
            foreach ($groups as $g) {
                $first = $rest[$g[0]]; $gap = abs(strtotime($first['date']) - $at);
                if ($gap > 172800) continue;
                $worst = 0.0;
                foreach (['in', 'out'] as $d) {
                    if (self::side($first, $d) !== self::side($s, $d)) continue 2;
                    // The pounds are compared separately, because fees can be split out differently.
                    if (empty($s[$d . 'Asset']) || Engine::isFiat($s[$d . 'Asset'])) continue;
                    $sum = 0.0; foreach ($g as $i) $sum += $rest[$i][$d . 'Qty'];
                    $worst = max($worst, abs($sum - $s[$d . 'Qty']) / max($sum, $s[$d . 'Qty'], 1e-12));
                }
                if ($worst > 0.01) continue;
                $paid = 0.0; foreach ($g as $i) { $v = self::money($rest[$i]); $paid = $v === null || $paid === null ? null : $paid + $v; }
                $was = self::money($s); if ($was === null) $paid = null;
                $cand[] = [$worst * 10 + $gap / 1728000, $g, $id, $worst <= 1e-4, $paid, $was];
            }
        }
        usort($cand, function ($a, $b) { return $a[0] <=> $b[0]; });
        $got = $used = [];
        foreach ($cand as [, $g, $id, $exact, $paid, $was]) {
            if (isset($used[$id]) || array_intersect_key($got, array_flip($g))) continue;
            $used[$id] = 1; foreach ($g as $i) $got[$i] = [$stored[$id], count($g), $exact, $paid, $was];
        }
        return $got;
    }
    private static function side(array $t, string $d): string { $a = $t[$d . 'Asset'] ?? ''; return in_array($a, self::DOLLARS, true) ? 'dollars' : $a; }

    private static function text(float $n): string { return html_entity_decode(gbp($n), ENT_QUOTES, 'UTF-8'); }
    private static function say(array $t): string
    {
        $s = array_filter([isset($t['outAsset']) ? amount($t['outQty'], $t['outAsset']) : '', isset($t['inAsset']) ? amount($t['inQty'], $t['inAsset']) : '']);
        return 'the one saved on ' . dmy(Engine::ukDay($t['date'])) . ' (' . html_entity_decode(implode(' for ', $s), ENT_QUOTES, 'UTF-8') . ')';
    }
}
