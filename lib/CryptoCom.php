<?php
/**
 * Crypto.com App CSV (Token Wallet and Cash Wallet exports). The Exchange's exports are a different format.
 * Column names and transaction kinds follow the open-source BittyTax and rotki importers.
 *
 * Every row ends up in exactly one list:
 *   txs   new, added when you press Import
 *   check could be new or could already be recorded; added only if ticked
 *   have  already recorded
 *   quiet no tax effect
 *   hand  can't be read safely, add by hand
 *   kinds a transaction kind this importer doesn't know yet; you choose what it is
 */
class CryptoCom
{
    const NEED = ['Timestamp (UTC)', 'Transaction Description', 'Currency', 'Amount', 'To Currency', 'To Amount', 'Native Currency', 'Native Amount', 'Transaction Kind'];
    const CHOICES = ['' => 'Leave out for now', 'income' => 'Reward or interest (income)', 'cashback' => 'Cashback or rebate', 'trade' => 'Buy, sell or swap', 'spend' => 'Payment', 'transfer' => 'Move between my wallets', 'ignore' => 'No tax effect, always leave out'];
    const KINDS = [
        'income' => ['crypto_earn_interest_paid', 'crypto_earn_extra_interest_paid', 'mco_stake_reward', 'supercharger_reward_to_app_credited', 'rewards_platform_deposit_credited', 'referral_bonus', 'referral_gift', 'campaign_reward',
            'finance.lockup.dpos_compound_interest.crypto_wallet', 'finance.dpos.non_compound_interest.crypto_wallet', 'finance.dpos.compound_interest.crypto_wallet', 'finance.crypto_earn.loyalty_program_extra_interest_paid.crypto_wallet'],
        'cashback' => ['referral_card_cashback', 'reimbursement', 'card_cashback_reverted', 'reimbursement_reverted', 'transfer_cashback', 'pay_checkout_reward', 'gift_card_reward', 'mobile_airtime_reward', 'reward.loyalty_program.trading_rebate.crypto_wallet'],
        'trade' => ['crypto_purchase', 'trading.crypto_purchase.google_pay', 'crypto_exchange', 'viban_purchase', 'van_purchase', 'crypto_viban_exchange', 'crypto_to_van_sell_order', 'recurring_buy_order',
            'trading.limit_order.cash_account.purchase_commit', 'trading.limit_order.fiat_wallet.sell_commit', 'trading.limit_order.crypto_wallet.exchange', 'card_top_up'],
        'spend' => ['crypto_payment'],
        'transfer' => ['crypto_withdrawal', 'crypto_deposit', 'crypto_to_exchange_transfer', 'exchange_to_crypto_transfer'],
        'friend' => ['crypto_transfer'],
        'ignore' => ['crypto_earn_program_created', 'crypto_earn_program_withdrawn', 'lockup_lock', 'lockup_unlock', 'lockup_upgrade', 'supercharger_deposit', 'supercharger_withdrawal', 'council_node_deposit_created', 'airdrop_locked',
            'finance.lockup.dpos_lock.crypto_wallet', 'finance.dpos.staking.crypto_wallet', 'finance.dpos.unstaking.crypto_wallet', 'viban_deposit_precredit', 'viban_deposit_precredit_repayment'],
        'hand' => ['admin_wallet_credited', 'crypto_payment_refund', 'airdrop_to_exchange_transfer', 'dynamic_coin_swap_bonus_exchange_deposit', 'lockup_swap_rebate', 'invest_deposit', 'invest_withdrawal'],
    ];
    const DOLLARS = ['USD', 'USDC', 'USDT'];
    const POUNDS = ['GBP', 'TGBP'];

    public static function is(array $header): bool { return !array_diff(array_map('strtolower', self::NEED), array_map('strtolower', $header)); }

    public static function kindOf(string $kind, array $learned): ?string
    {
        foreach (self::KINDS as $what => $list) if (in_array($kind, $list, true)) return $what;
        if (preg_match('/^trading\.limit_order\..+_(un)?lock$/', $kind)) return 'ignore';
        if (preg_match('/^(.+)_(debited|credited)$/', $kind, $m) && ($m[1] === 'dust_conversion' || preg_match('/swap$/', $m[1]))) return 'pair';
        return ($learned[$kind] ?? '') ?: null;
    }

    /** $stored is every transaction already saved. $learned is kind => choice for kinds not listed above. */
    public static function read(array $rows, int $h, array $learned, array $stored): array
    {
        $out = ['txs' => [], 'check' => [], 'have' => [], 'quiet' => [], 'hand' => [], 'kinds' => [], 'until' => null, 'source' => 'Crypto.com'];
        $ids = array_column($stored, null, 'id'); $seen = $items = $pairs = [];
        // Rows added earlier from a Crypto.com statement (ids starting cdc:) settle everything up to the last one.
        foreach ($stored as $t) if (strncmp($t['id'], 'cdc:', 4) === 0) $out['until'] = max($out['until'] ?? '', $t['date']);
        $col = []; foreach ($rows[$h] as $i => $k) $col[strtolower($k)] = $i;

        foreach (array_slice($rows, $h + 1) as $r) {
            $g = function ($k) use ($r, $col) { return trim($r[$col[strtolower($k)]] ?? ''); };
            $line = implode(', ', $r); $put = function ($list, $why) use (&$out, $line) { $out[$list][] = ['row' => $line, 'reason' => $why]; };
            $kind = $g('Transaction Kind'); $date = Importers::parseDate($g('Timestamp (UTC)'));
            $q = Importers::num($g('Amount')); $q2 = Importers::num($g('To Amount')); $nat = Importers::num($g('Native Amount'));
            // Pound tokens such as TGBP: rows from before the last import stay as pounds. Newer ones count as a coin, like USDT and USDC.
            $old = $date && $out['until'] !== null && $date <= $out['until'];
            $a = self::coin($g('Currency'), $old); $a2 = self::coin($g('To Currency'), $old); $nc = self::coin($g('Native Currency'), true);
            if (!$date || $a === '' || $q === null) { $put('hand', 'Could not read the date, coin or amount'); continue; }
            if ($q2 === null && $g('To Amount') !== '') { $put('hand', 'Could not read the "To Amount"'); continue; }
            if (Engine::isFiat($a) && ($a2 === '' || Engine::isFiat($a2)) && !in_array($kind, ['crypto_purchase', 'trading.crypto_purchase.google_pay'], true)) { $put('quiet', 'Ordinary money only, no tax effect'); continue; }
            $what = $kind === '' ? 'hand' : self::kindOf($kind, $learned);
            if ($what === null || isset($learned[$kind])) $out['kinds'][$kind] = ['n' => ($out['kinds'][$kind]['n'] ?? 0) + 1, 'eg' => $g('Transaction Description') . ', ' . $g('Amount') . ' ' . $a, 'as' => $learned[$kind] ?? ''];
            if ($what === null) continue;
            if ($what === 'ignore') { $put('quiet', 'Lock, unlock or staking move, no tax effect'); continue; }
            if ($what === 'hand') { $put('hand', $kind === '' ? 'No transaction kind on this row' : "\"$kind\" can mean different things for tax. Add it by hand if it matters"); continue; }
            if ($q == 0) { $put('quiet', 'Zero amount, no tax effect'); continue; }
            // Same row in a later export gives the same id. Truly identical rows get #2, #3 and so on, so none are lost.
            $key = Importers::hash(implode('|', [$date, $kind, $a, sprintf('%.10F', $q), $a2, sprintf('%.10F', $q2 ?? 0)]));
            $n = $seen["k$key"] = ($seen["k$key"] ?? 0) + 1;
            $it = ['what' => $what, 'kind' => $kind, 'q' => $q, 'a' => $a, 'nat' => $nat === null ? null : abs($nat), 'nc' => $nc, 'line' => $line,
                'tx' => ['id' => "cryptocom:$key" . ($n > 1 ? "#$n" : ''), 'date' => $date, 'wallet' => 'Crypto.com', 'source' => 'crypto.com', 'note' => $g('Transaction Description')]];
            if ($what === 'pair') { $pairs[$date . '|' . preg_replace('/_(debited|credited)$/', '', $kind)][] = $it; continue; }
            $res = self::build($it, $a2, $q2);
            if (is_string($res)) { $put('hand', $res); continue; }
            $it['tx'] = $res; $items[] = $it;
        }
        foreach ($pairs as $name => $legs) self::pair($name, $legs, $items, $out);
        usort($items, function ($x, $y) { return strcmp($x['tx']['date'], $y['tx']['date']); });
        $items = self::reversals($items, $ids, $out);

        // Anything saved by an earlier import of this kind of file is recognised by its id.
        $rest = [];
        foreach ($items as $it) if (isset($ids[$it['tx']['id']])) { $out['have'][] = ['row' => $it['line'], 'reason' => 'Imported before']; unset($ids[$it['tx']['id']]); } else $rest[] = $it;
        $match = self::match($rest, $ids, $out['until']); $totals = self::totals($stored);

        foreach ($rest as $i => $it) {
            $t = $it['tx']; $old = $out['until'] !== null && $t['date'] <= $out['until']; $m = $match[$i] ?? null;
            $done = function ($why) use (&$out, $it) { $out['have'][] = ['row' => $it['line'], 'reason' => $why]; };
            $ask = function ($why) use (&$out, $t) { $out['check'][] = ['tx' => $t, 'reason' => $why]; };
            if ($old) {
                if ($m) $done('Same as ' . self::say($m));
                elseif ($t['type'] === 'transfer') $done('Your records up to ' . dmy(Engine::ukDay($out['until'])) . ' leave out moves between your own wallets');
                elseif (in_array($t['type'], ['income', 'cashback'], true) && max($totals[self::period($t['date']) . '|' . $t['type'] . '|' . $t['inAsset']] ?? '', $totals[self::period($t['date'], true) . '|' . $t['type'] . '|' . $t['inAsset']] ?? '') >= $t['date']) $done('Already counted in the monthly total');
                elseif ($it['kind'] === 'dust_conversion_debited' && isset($totals['dust|' . substr($t['date'], 0, 4)])) $done('Already counted in that year\'s "Small leftovers" total');
                else $ask('From a period you already have on record, but no matching transaction was found');
            } elseif ($m) $ask('Looks like ' . self::say($m));
            elseif (in_array('USD', [$t['inAsset'] ?? '', $t['outAsset'] ?? ''], true)) $ask('Uses real US dollars, but your settings may count USD as a stablecoin');
            elseif ($it['what'] === 'friend') $ask('Sent to or from another person. Recorded as a gift if you tick it, so change the type afterwards if it was a payment');
            elseif ($it['what'] === 'pair' && $it['kind'] !== 'dust_conversion_debited') $ask('A coin swap run by Crypto.com. Recorded as a trade if you tick it, but a like-for-like rebrand usually isn\'t taxed');
            else $out['txs'][] = $t;
        }
        return $out;
    }

    /** The app's old cash balances (TCAD and so on) are plain money. TGBP only is where $pounds says so. */
    private static function coin(string $c, bool $pounds): string
    {
        $c = strtoupper($c);
        if ($c === 'TGBP') return $pounds ? 'GBP' : 'TGBP';
        return ['TCAD' => 'CAD', 'TAUD' => 'AUD'][$c] ?? $c;
    }

    /** A finished transaction, or a sentence saying why it can't be made. */
    private static function build(array $it, string $a2, ?float $q2)
    {
        $t = $it['tx']; $q = abs($it['q']); $a = $it['a']; $into = $it['q'] > 0; $nat = $it['nat'];
        $side = $into ? ['inAsset' => $a, 'inQty' => $q] : ['outAsset' => $a, 'outQty' => $q];
        $value = $nat === null || $it['nc'] === '' ? [] : ($it['nc'] === 'GBP' ? ['valueGbp' => $nat] : ['valueFx' => ['ccy' => $it['nc'], 'amount' => $nat]]);
        switch ($it['what']) {
            case 'trade':
                if ($a2 !== '' && $q2) $t += ['type' => 'trade', 'outAsset' => $a, 'outQty' => $q, 'inAsset' => $a2, 'inQty' => abs($q2)];
                elseif (!$nat || $it['nc'] === '' || $it['nc'] === $a) return 'Buy or sell with no price';
                else $t += ['type' => 'trade'] + $side + ($into ? ['outAsset' => $it['nc'], 'outQty' => $nat] : ['inAsset' => $it['nc'], 'inQty' => $nat]);
                if ($t['inAsset'] === $t['outAsset']) return 'Both sides are the same coin';
                // When money changed hands, that amount is the value.
                return $t + (Engine::isFiat($t['inAsset']) || Engine::isFiat($t['outAsset']) ? [] : $value);
            case 'cashback': return $t + ['type' => 'cashback', 'valueGbp' => 0.0] + $side; // a discount on spending: no income, no cost
            case 'income': return $t + ['type' => 'income'] + $side + $value;
            case 'spend': return $into ? 'A payment that added coins, probably a refund. Add it by hand' : $t + ['type' => 'spend'] + $side + $value;
            case 'friend': return $t + ['type' => $into ? 'gift_in' : 'gift_out'] + $side + $value;
            default: return $t + ['type' => 'transfer'] + $side;
        }
    }

    /** Dust conversions and swaps come as separate rows with the same time: coins out, then one coin in. */
    private static function pair(string $name, array $legs, array &$items, array &$out): void
    {
        $in = array_values(array_filter($legs, function ($l) { return $l['q'] > 0; })); $gone = array_values(array_filter($legs, function ($l) { return $l['q'] < 0; }));
        $sum = array_sum(array_column($gone, 'nat'));
        if (count($in) !== 1 || !$gone || (count($gone) > 1 && $sum <= 0)) {
            foreach ($legs as $l) $out['hand'][] = ['row' => $l['line'], 'reason' => 'Part of a conversion whose other half is missing or has no value. Add it by hand'];
            return;
        }
        foreach ($gone as $l) {
            $part = count($gone) === 1 ? 1.0 : $l['nat'] / $sum;
            $money = $l['nat'] === null || $l['nc'] === '' ? [] : ($l['nc'] === 'GBP' ? ['valueGbp' => $l['nat']] : ['valueFx' => ['ccy' => $l['nc'], 'amount' => $l['nat']]]);
            $l['tx'] += ['type' => $part > 0 ? 'trade' : 'spend', 'outAsset' => $l['a'], 'outQty' => -$l['q']] + ($part > 0 ? ['inAsset' => $in[0]['a'], 'inQty' => $in[0]['q'] * $part] : []) + $money;
            $l['line'] .= ' => ' . $in[0]['line']; $items[] = $l;
        }
    }

    /** Cashback that was taken back again cancels the original instead of counting as a sale. */
    private static function reversals(array $items, array $ids, array &$out): array
    {
        $drop = [];
        foreach ($items as $i => $it) {
            if (!in_array($it['tx']['type'], ['income', 'cashback'], true) || $it['q'] > 0) continue;
            $drop[$i] = 1; $hit = null;
            if ($out['until'] !== null && $it['tx']['date'] <= $out['until']) { $out['have'][] = ['row' => $it['line'], 'reason' => 'Taken back before ' . dmy(Engine::ukDay($out['until'])) . ', so already part of your records']; continue; }
            for ($j = $i - 1; $j >= 0; $j--) {
                $o = $items[$j];
                if (!isset($drop[$j]) && $o['tx']['type'] === $it['tx']['type'] && $o['a'] === $it['a'] && abs($o['q'] + $it['q']) < 1e-9 && ($out['until'] === null || $o['tx']['date'] > $out['until'])) { $hit = $j; break; }
            }
            if ($hit === null) $out['hand'][] = ['row' => $it['line'], 'reason' => 'A reward was taken back, but the original isn\'t in this file. Lower or delete the original by hand'];
            elseif (isset($ids[$items[$hit]['tx']['id']])) $out['hand'][] = ['row' => $it['line'], 'reason' => 'A reward you imported before was taken back. Delete the one from ' . dmy(Engine::ukDay($items[$hit]['tx']['date'])) . ' by hand'];
            else { $drop[$hit] = 1; foreach ([$items[$hit], $it] as $x) $out['quiet'][] = ['row' => $x['line'], 'reason' => 'Given and then taken back, no tax effect']; }
        }
        return array_values(array_diff_key($items, $drop));
    }

    /** Pairs each row with at most one saved transaction, closest first, so two real look-alikes need two saved ones. */
    private static function match(array $rest, array $stored, ?string $until): array
    {
        $cand = [];
        $stored = array_filter($stored, function ($t) { $w = $t['wallet'] ?? ''; return ($w === '' || (stripos($w, 'crypto') !== false && !in_array($t['source'] ?? '', ['etherscan', 'wallet'], true)) || ($t['source'] ?? '') === 'manual') && strpos($t['note'] ?? '', 'monthly total') === false; });
        foreach ($stored as $id => $s) {
            $at = strtotime($s['date']); $ours = strncmp($id, 'cryptocom:', 10) === 0;
            foreach ($rest as $i => $it) {
                $t = $it['tx']; $gap = abs(strtotime($t['date']) - $at);
                if ($gap > ($ours ? 300 : 172800)) continue;
                $score = $gap / 1728000;
                foreach (['in', 'out'] as $d) {
                    $x = $t[$d . 'Asset'] ?? ''; $y = $s[$d . 'Asset'] ?? '';
                    if ($x !== $y && !(in_array($x, self::DOLLARS, true) && in_array($y, self::DOLLARS, true)) && !(in_array($x, self::POUNDS, true) && in_array($y, self::POUNDS, true))) continue 2;
                    if ($x === '') continue;
                    $off = abs($t[$d . 'Qty'] - $s[$d . 'Qty']) / max($t[$d . 'Qty'], $s[$d . 'Qty'], 1e-12);
                    if ($off > ($ours ? 1e-6 : 0.01)) continue 2;
                    $score += $off * 10;
                }
                $cand[] = [$score, $i, $id];
            }
        }
        usort($cand, function ($a, $b) { return $a[0] <=> $b[0]; });
        $got = $used = [];
        foreach ($cand as [, $i, $id]) if (!isset($got[$i]) && !isset($used[$id])) { $got[$i] = $stored[$id]; $used[$id] = 1; }
        return $got;
    }

    private static function say(array $t): string
    {
        $s = array_filter([isset($t['outAsset']) ? amount($t['outQty'], $t['outAsset']) : '', isset($t['inAsset']) ? amount($t['inQty'], $t['inAsset']) : '']);
        return 'the one saved on ' . dmy(Engine::ukDay($t['date'])) . ' (' . html_entity_decode(implode(' for ', $s), ENT_QUOTES, 'UTF-8') . ')';
    }

    /** Months, with April split where the tax year changes. Some totals run to midnight UTC and some to midnight UK time, so both are tried. */
    private static function period(string $iso, bool $uk = false): string { $d = $uk ? Engine::ukDay($iso) : substr($iso, 0, 10); return substr($d, 0, 7) . (substr($d, 5, 2) === '04' && $d <= substr($d, 0, 7) . '-05' ? 'a' : ''); }

    /** Rewards and cashback were saved as monthly totals, dated at the last item they include. */
    private static function totals(array $stored): array
    {
        $out = [];
        foreach ($stored as $t) {
            $n = $t['note'] ?? '';
            if (strpos($n, 'monthly total') !== false && isset($t['inAsset'])) foreach ([false, true] as $uk) { $k = self::period($t['date'], $uk) . '|' . $t['type'] . '|' . $t['inAsset']; $out[$k] = max($out[$k] ?? '', $t['date']); }
            if (strpos($n, 'Small leftovers') === 0) $out['dust|' . substr($t['date'], 0, 4)] = $t['date'];
        }
        return $out;
    }
}

function view_cryptocom(array $r, array $p): string
{
    $line = function (array $t, string $first) {
        $v = $t['valueGbp'] ?? null; if ($v === null) foreach (['in', 'out'] as $d) if (($t[$d . 'Asset'] ?? '') === 'GBP') $v = $t[$d . 'Qty'];
        return "<tr>$first<td class=\"nw\">" . dmy(Engine::ukDay($t['date'])) . '</td><td>' . TYPES[$t['type']] . '<div class="small muted">' . hush(clip($t['note'], 70)) . '</div></td><td class="n">' . pamount($t['outQty'] ?? null, $t['outAsset'] ?? null) . '</td><td class="n">' . pamount($t['inQty'] ?? null, $t['inAsset'] ?? null) . '</td><td class="n">' . ($v === null || in_array($t['type'], ['transfer', 'cashback'], true) ? '' : pgbp($v)) . '</td>';
    };
    $list = function (array $rows, string $title, bool $open) {
        if (!$rows) return '';
        $h = '<details' . ($open ? ' open' : '') . '><summary>' . $title . '</summary><div class="scroll" style="margin-top:10px"><table><tbody>';
        foreach (array_slice($rows, 0, 1000) as $s) $h .= '<tr><td class="small" style="min-width:220px">' . hush($s['reason']) . '</td><td class="small muted">' . hush(clip($s['row'], 220)) . '</td></tr>';
        return $h . '</tbody></table></div>' . (count($rows) > 1000 ? '<p class="small muted">Showing the first 1,000.</p>' : '') . '</details>';
    };
    $n = count($r['txs']); $c = count($r['check']); $shown = array_slice($r['check'], 0, 400); $cols = '<th>Date</th><th>Type</th><th class="n">Out</th><th class="n">In</th><th class="n">Value</th>';
    $h = '<section class="card"><div class="card-head"><h2>' . plural($n, 'new transaction', 'new transactions') . ' from ' . e($r['source']) . '</h2><span class="small muted">' . e($p['name']) . '</span></div><div class="stack"><p class="muted">Nothing is saved until you press Import.' . ($r['until'] && $r['source'] === 'Coinbase' ? ' Your records already hold Coinbase trades up to ' . dmy(Engine::ukDay($r['until'])) . '. Older rows without a match are shown but not added.' : ($r['until'] ? ' Your records already cover Crypto.com up to ' . dmy(Engine::ukDay($r['until'])) . ', so only later rows are added.' : '')) . '</p>';
    if ($r['kinds']) {
        $h .= '<form method="post" action="index.php" class="stack">' . csrf() . '<input type="hidden" name="do" value="cdc-kinds"><p>' . (in_array('', array_column($r['kinds'], 'as'), true) ? '<span class="warnmark">!</span><b>This file uses transaction kinds the tracker doesn\'t know.</b> <span class="muted">Say what they are. Your choice is remembered when you import.</span>' : '<span class="muted">Transaction kinds you\'ve explained. Change them here if one is wrong.</span>') . '</p><div class="tw"><table><tbody>';
        foreach ($r['kinds'] as $k => $x) $h .= '<tr><td><b>' . e($k) . '</b><div class="small muted">' . plural($x['n'], 'row', 'rows') . ', for example: ' . hush(clip($x['eg'], 90)) . '</div></td><td class="n">' . select('kind[' . e($k) . ']', CryptoCom::CHOICES, $x['as'], 'aria-label="What ' . e($k) . ' means"') . '</td></tr>';
        $h .= '</tbody></table></div><div><button class="btn">Apply</button></div></form>';
    }
    $h .= '<form method="post" action="index.php" id="cdc" class="stack">' . csrf() . '<input type="hidden" name="do" value="commit">';
    if ($n) {
        $by = []; foreach (array_count_values(array_column($r['txs'], 'type')) as $k => $x) $by[] = TYPES[$k] . ' ' . $x;
        $h .= '<p class="small muted">' . implode(' · ', $by) . '</p><div class="scroll"><table><thead><tr>' . $cols . '</tr></thead><tbody>';
        foreach (array_reverse($r['txs']) as $t) $h .= $line($t, '') . '</tr>';
        $h .= '</tbody></table></div>';
    }
    if ($c) {
        $h .= '<div><h3 style="font-size:15px"><span class="warnmark">!</span>' . plural($c, 'row needs', 'rows need') . ' your say</h3><p class="small muted">These are left out unless you tick them.' . ($c > 400 ? ' Showing the first 400. Import the file again for the rest.' : '') . '</p></div><div class="scroll"><table><thead><tr><th>Add</th>' . $cols . '<th>Why</th></tr></thead><tbody>';
        foreach ($shown as $x) $h .= $line($x['tx'], '<td><input type="checkbox" name="pick[]" value="' . e($x['tx']['id']) . '" aria-label="Add this one"></td>') . '<td class="small" style="min-width:200px">' . hush($x['reason']) . '</td></tr>';
        $h .= '</tbody></table></div>';
    }
    if (!empty($r['earned'])) {
        $h .= '<div><h3 style="font-size:15px">Interest on cash</h3><p class="small muted">Not added, because it isn\'t crypto and doesn\'t affect capital gains. It normally counts as savings interest for income tax.</p></div><dl class="sum" style="max-width:420px">';
        foreach ($r['earned'] as $y => $by) foreach ($by as $a => $x) $h .= '<dt>' . Engine::taxYearLabel($y) . '</dt><dd>' . pamount($x, $a) . '</dd>';
        $h .= '</dl>';
    }
    if (array_filter($r['txs'], function ($t) { return $t['type'] === 'transfer'; })) $h .= '<p class="small muted">Deposits and withdrawals are treated as moves between your own wallets. If any were payments or gifts, change their type afterwards.</p>';
    $h .= '</form>' . $list($r['hand'], plural(count($r['hand']), 'row', 'rows') . ' could not be imported', true)
        . $list($r['diff'] ?? [], plural(count($r['diff'] ?? []), 'row', 'rows') . ' already in your records at a different cost', true)
        . $list($r['moves'] ?? [], plural(count($r['moves'] ?? []), 'coin move', 'coin moves') . ' in or out of Coinbase, not added. If one was a payment or a gift, add it by hand', true) . $list($r['have'], plural(count($r['have']), 'row', 'rows') . ' already in your records', false) . $list($r['quiet'], plural(count($r['quiet']), 'row', 'rows') . ' with no tax effect', false) . $list($r['interest'] ?? [], plural(count($r['interest'] ?? []), 'interest payout', 'interest payouts'), false);
    return $h . '</div><div class="actions">' . act('cancel-import', 'Cancel') . '<button class="btn primary" form="cdc"' . ($n || $c ? '' : ' disabled') . '>' . ($n || !$c ? "Import $n" . ($c ? ' and any ticked' : '') : 'Import ticked rows') . '</button></div></section>';
}
