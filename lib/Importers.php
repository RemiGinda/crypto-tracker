<?php
/** CSV importers. Each returns ['txs' => [], 'skipped' => [['row','reason']], 'source' => '']. Nothing is dropped silently. */
class Importers
{
    const FIELDS = [
        'date' => ['Date', ['date', 'time', 'timestamp', 'datetime', 'date (utc)', 'utc_time', 'date(utc)', 'completed date', 'created at']],
        'type' => ['Type', ['type', 'transaction type', 'tag', 'label', 'operation', 'kind']],
        'inAsset' => ['Received coin', ['received asset', 'received currency', 'buy asset', 'buy currency', 'to asset', 'to currency', 'incoming asset']],
        'inQty' => ['Received amount', ['received amount', 'received quantity', 'buy amount', 'buy quantity', 'to amount', 'incoming amount']],
        'outAsset' => ['Sent coin', ['sent asset', 'sent currency', 'sell asset', 'sell currency', 'from asset', 'from currency', 'outgoing asset']],
        'outQty' => ['Sent amount', ['sent amount', 'sent quantity', 'sell amount', 'sell quantity', 'from amount', 'outgoing amount']],
        'side' => ['Buy/sell side', ['side', 'buy/sell', 'direction']],
        'asset' => ['Coin', ['asset', 'coin', 'symbol', 'base asset', 'base currency']],
        'qty' => ['Coin amount', ['quantity', 'qty', 'executed', 'filled', 'base amount']],
        'quote' => ['Paid/received in', ['quote', 'quote asset', 'quote currency']],
        'total' => ['Total paid/received', ['total', 'quote amount', 'total value']],
        'feeAsset' => ['Fee coin', ['fee asset', 'fee currency', 'fee coin']],
        'feeQty' => ['Fee amount', ['fee amount', 'fee', 'fees', 'fee quantity']],
        'valueGbp' => ['Value in GBP', ['value gbp', 'value (gbp)', 'gbp value', 'net worth amount']],
        'wallet' => ['Wallet', ['wallet', 'exchange', 'account']],
        'note' => ['Note', ['note', 'notes', 'description', 'comment', 'remark']],
    ];
    const TEMPLATE = "Date,Type,Received Amount,Received Asset,Sent Amount,Sent Asset,Fee Amount,Fee Asset,Value GBP,Wallet,Note\n2025-01-15 10:30,trade,0.01,BTC,800,GBP,4,GBP,,Example exchange,Bought BTC\n2025-02-01,income,0.002,ETH,,,,,5.20,Example wallet,Staking reward\n";

    public static function parseCSV(string $text): array
    {
        if (strncmp($text, "\xFF\xFE", 2) === 0) $text = iconv('UTF-16LE', 'UTF-8//IGNORE', substr($text, 2));
        if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) $text = substr($text, 3);
        if (!preg_match('//u', $text)) $text = iconv('Windows-1252', 'UTF-8//IGNORE', $text);
        $first = implode("\n", array_slice(preg_split('/\r?\n/', $text), 0, 8));
        $n = function ($c) use ($first) { return substr_count($first, $c); };
        $sep = $n(';') > $n(',') ? ';' : ($n("\t") > $n(',') ? "\t" : ',');
        $rows = []; $row = []; $cell = ''; $q = false;
        for ($i = 0, $len = strlen($text); $i < $len; $i++) {
            $c = $text[$i];
            if ($q) {
                if ($c === '"') { if ($i + 1 < $len && $text[$i + 1] === '"') { $cell .= '"'; $i++; } else $q = false; } else $cell .= $c;
            } elseif ($c === '"') $q = true;
            elseif ($c === $sep) { $row[] = $cell; $cell = ''; }
            elseif ($c === "\n") { $row[] = $cell; $rows[] = $row; $row = []; $cell = ''; }
            elseif ($c !== "\r") $cell .= $c;
        }
        if ($cell !== '' || $row) { $row[] = $cell; $rows[] = $row; }
        $out = [];
        foreach ($rows as $r) { $r = array_map('trim', $r); if (implode('', $r) !== '') $out[] = $r; }
        return $out;
    }

    /** "£1,234.50", "-0.5", "1e-7", "(12.00)" to a number. Blank or unreadable gives null. */
    public static function num($s): ?float
    {
        $t = trim((string)$s);
        if ($t === '') return null;
        $neg = (bool)preg_match('/^\(.*\)$/', $t);
        // Decimal comma ("0,15" or "12,5"), as opposed to a thousands comma ("1,234")
        $c = preg_replace('/[^0-9,.]/', '', $t);
        if (preg_match('/^\d+,\d+$/', $c) && !preg_match('/^[1-9]\d{0,2},\d{3}$/', $c)) $t = preg_replace('/,/', '.', $t, 1);
        // Allow a currency sign, a ticker and separators around the number, and nothing else.
        $t = preg_replace('/^\(|\)$/', '', $t);
        $t = str_replace("\u{2212}", '-', $t);
        $t = preg_replace("/[£\$€\s,_']/u", '', $t);
        $t = preg_replace('/^([+-]?)[A-Z]{2,6}(?=[\d.])/', '$1', $t);
        $t = preg_replace('/(\d)[A-DF-Za-df-z][A-Za-z0-9]{1,9}$|(\d)[eE][A-Za-z]{1,9}$/', '$1$2', $t);
        if (!preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $t)) return null;
        $n = (float)$t;
        return is_finite($n) ? ($neg ? -$n : $n) : null;
    }

    /** $order 'dmy' or 'mdy' for slash dates. $zone 'utc' or 'london' for times with no offset. */
    public static function parseDate(?string $s, string $order = 'dmy', string $zone = 'utc'): ?string
    {
        $s = trim((string)$s);
        if (preg_match('~^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(.*)$~', $s, $m)) [, $y, $mo, $d, $rest] = $m;
        elseif (preg_match('~^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})(.*)$~', $s, $m)) {
            [, $d, $mo, $y, $rest] = $m;
            if ($order === 'mdy') [$d, $mo] = [$mo, $d];
        } elseif (preg_match('~^(\d{1,2})[ -]([A-Za-z]{3})[a-z]*[ -](\d{4})(.*)$~', $s, $m)) {
            [, $d, $name, $y, $rest] = $m;
            $p = strpos('janfebmaraprmayjunjulaugsepoctnovdec', strtolower($name));
            if ($p === false || $p % 3) return null;
            $mo = $p / 3 + 1;
        } else return null;
        [$y, $mo, $d] = [(int)$y, (int)$mo, (int)$d];
        if (!checkdate($mo, $d, $y)) return null;
        $iso = function (int $ts) { return gmdate('Y-m-d\TH:i:s', $ts) . '.000Z'; };
        if (!preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?\s*(am|pm)?\s*(Z|UTC|GMT|[+-]\d{2}:?\d{2})?/i', $rest, $t)) return $iso(gmmktime(12, 0, 0, $mo, $d, $y)); // date only: keep it on that UK day
        $h = (int)$t[1];
        if (!empty($t[4])) $h = $h % 12 + (strtolower($t[4]) === 'pm' ? 12 : 0);
        $ts = gmmktime($h, (int)$t[2], (int)($t[3] ?? 0), $mo, $d, $y);
        $z = strtoupper($t[5] ?? '');
        if ($z === '' && $zone === 'london') return $iso((new DateTimeImmutable(gmdate('Y-m-d H:i:s', $ts), new DateTimeZone('Europe/London')))->getTimestamp());
        if (preg_match('/([+-])(\d{2}):?(\d{2})/', $z, $o)) $ts -= ($o[1] === '-' ? -1 : 1) * ((int)$o[2] * 3600 + (int)$o[3] * 60);
        return $iso($ts);
    }

    // The next three give the same ids as the browser version, so its backups and new imports don't clash.
    private static function imul(int $a, int $b): int { return (($a & 0xffff) * $b + ((((($a >> 16) & 0xffff) * ($b & 0xffff)) & 0xffff) << 16)) & 0xffffffff; }
    public static function hash(string $s): string
    {
        $a = 0xdeadbeef; $b = 0x41c6ce57;
        foreach ($s === '' ? [] : unpack('v*', iconv('UTF-8', 'UTF-16LE', $s)) as $c) { $a = self::imul($a ^ $c, 2654435761); $b = self::imul($b ^ $c, 1597334677); }
        return base_convert((string)$a, 10, 36) . base_convert((string)$b, 10, 36);
    }
    private static function plain(float $n): string
    {
        if (!preg_match('/^(-?)(\d)(?:\.(\d+))?e([+-]?\d+)$/i', json_encode($n), $m)) return preg_replace('/\.0$/', '', json_encode($n));
        $dig = $m[2] . rtrim($m[3], '0'); $e = (int)$m[4];
        if ($e < -6 || $e >= 21) return $m[1] . $dig[0] . (strlen($dig) > 1 ? '.' . substr($dig, 1) : '') . 'e' . ($e > 0 ? '+' : '') . $e;
        return $m[1] . ($e < 0 ? '0.' . str_repeat('0', -$e - 1) . $dig : str_pad($dig, $e + 1, '0'));
    }
    private static function idMaker(string $prefix): callable
    {
        $seen = [];
        return function (string $key) use (&$seen, $prefix) { $n = $seen['k' . $key] = ($seen['k' . $key] ?? 0) + 1; return "$prefix:$key" . ($n > 1 ? "#$n" : ''); };
    }

    private static function headerIndex(array $rows, array $need): int
    {
        foreach ($rows as $i => $r) { $low = array_map('strtolower', $r); if (!array_diff(array_map('strtolower', $need), $low)) return $i; }
        return -1;
    }
    private static function objects(array $rows, int $h): array
    {
        $out = [];
        foreach (array_slice($rows, $h + 1) as $r) { $o = ['_row' => $r]; foreach ($rows[$h] as $i => $k) $o[$k] = $r[$i] ?? ''; $out[] = $o; }
        return $out;
    }
    public static function detect(array $rows): string
    {
        if (self::headerIndex($rows, ['Timestamp', 'Transaction Type', 'Asset', 'Quantity Transacted']) >= 0) return 'coinbase';
        if (self::headerIndex($rows, self::CT) >= 0) return 'cointracking';
        if (self::headerIndex($rows, ['refid', 'time', 'type', 'asset', 'amount', 'fee']) >= 0) return 'kraken';
        if (self::headerIndex($rows, CryptoCom::NEED) >= 0) return 'cryptocom';
        return 'mapped';
    }

    // ---- Coinbase transaction history
    public static function coinbase(array $rows): array
    {
        $h = self::headerIndex($rows, ['Timestamp', 'Transaction Type', 'Asset', 'Quantity Transacted']);
        $txs = $skipped = $lines = []; $mk = self::idMaker('coinbase');
        foreach (self::objects($rows, $h) as $o) {
            $skip = function ($reason) use (&$skipped, $o) { $skipped[] = ['row' => implode(', ', $o['_row']), 'reason' => $reason]; };
            $abs = function ($v) { $n = self::num($v); return $n === null ? null : abs($n); };
            $type = $o['Transaction Type']; $asset = strtoupper($o['Asset']);
            $date = self::parseDate($o['Timestamp']); $raw = self::num($o['Quantity Transacted']);
            if (!$date || $raw === null) { $skip('Could not read the date or quantity'); continue; }
            $qty = abs($raw); $notes = $o['Notes'] ?? '';
            $ccy = strtoupper($o['Price Currency'] ?? $o['Spot Price Currency'] ?? '') ?: 'GBP';
            $sub = $abs($o['Subtotal'] ?? '');
            $total = $abs($o['Total (inclusive of fees and/or spread)'] ?? $o['Total (inclusive of fees)'] ?? '');
            $fee = self::num($o['Fees and/or Spread'] ?? $o['Fees'] ?? '') ?: 0;
            if ($fee < 0 && $total !== null) $sub = $total; // a negative fee is a rounding or price credit, so the total is what was paid
            if ($fee < 1e-9) $fee = 0;
            $key = ($o['ID'] ?? '') ?: self::hash(implode('|', [$o['Timestamp'], $type, $asset, self::plain($raw), $notes]));
            $base = ['id' => $mk($key), 'date' => $date, 'wallet' => 'Coinbase', 'source' => 'coinbase', 'note' => $notes]; $lines[$base['id']] = implode(', ', $o['_row']);
            $fx = function ($n) use ($ccy) { return $n === null ? null : ['ccy' => $ccy, 'amount' => $n]; };
            $t = strtolower($type); $fiat = Engine::isFiat($asset);
            if (preg_match('/^(advanced? trade )?(buy|sell)$/', $t)) {
                $sell = substr($t, -4) === 'sell';
                $m = preg_match('/for\s+[£€$]?([\d,.]+)\s+([A-Z0-9]+)(?:\s+on\s+[A-Z0-9]+-[A-Z0-9]+\s+at\s+([\d,.]+))?/iu', $notes, $x) ? $x : null;
                $quote = $m ? strtoupper($m[2]) : $ccy; $feeBits = [];
                if ($quote === $ccy) {
                    if ($sub === null) { $skip('No subtotal on this row'); continue; }
                    $money = [$ccy, $sub];
                    if ($fee) $feeBits = ['feeAsset' => $ccy, 'feeQty' => $fee];
                } else {
                    $net = self::num($m[1]); $gross = !empty($m[3]) ? $qty * self::num($m[3]) : $net; $f = abs($gross - $net);
                    $money = [$quote, $gross];
                    if ($f > 1e-9) $feeBits = ['feeAsset' => $quote, 'feeQty' => $f, 'feeFx' => $fee ? $fx($fee) : null];
                }
                $txs[] = $base + ['type' => 'trade'] + ($sell ? ['outAsset' => $asset, 'outQty' => $qty, 'inAsset' => $money[0], 'inQty' => $money[1]] : ['inAsset' => $asset, 'inQty' => $qty, 'outAsset' => $money[0], 'outQty' => $money[1]]) + $feeBits + ['valueFx' => $fx($sub)];
            } elseif ($t === 'convert') {
                if (!preg_match('/to\s+([\d,.]+)\s+([A-Z0-9]+)/i', $notes, $m)) { $skip('Convert row with no "to" amount in its notes'); continue; }
                if (strtoupper($m[2]) === $asset) { $skip('Second half of a convert already imported'); continue; }
                // Coinbase nets its spread off what you receive, so the value is the lower of the two figures.
                $txs[] = $base + ['type' => 'trade', 'outAsset' => $asset, 'outQty' => $qty, 'inAsset' => strtoupper($m[2]), 'inQty' => self::num($m[1]), 'valueFx' => $fx($sub !== null && $fee ? min($sub, $total ?? $sub) : ($total ?? $sub))];
            } elseif (preg_match('/reward|staking income|coinbase earn|interest|inflation|rebate/', $t) || ($t === 'receive' && preg_match('/coinbase (earn|rewards|referral)/i', $notes))) {
                $txs[] = $base + ['type' => $fiat ? 'cash' : 'income', 'inAsset' => $asset, 'inQty' => $qty, 'valueFx' => $fx($total ?? $sub)];
            } elseif (preg_match('/^(send|receive|retail mgx dex send|(exchange|pro|prime) (deposit|withdrawal)|deposit|withdrawal)$/', $t)) {
                $into = preg_match('/receive|exchange withdrawal|pro withdrawal|prime withdrawal/', $t) || $t === 'deposit';
                $txs[] = $base + ['type' => $fiat ? 'cash' : 'transfer'] + ($into ? ['inAsset' => $asset, 'inQty' => $qty] : ['outAsset' => $asset, 'outQty' => $qty]);
            } elseif (preg_match('/^(card spend|subscription|admin debit)$/', $t)) {
                $txs[] = $base + ['type' => $fiat ? 'cash' : 'spend', 'outAsset' => $asset, 'outQty' => $qty, 'valueFx' => $fx($total ?? $sub)];
            } elseif (preg_match('/vault withdrawal|savings|staking transfer|unstaking transfer/', $t)) $skip('Internal move inside Coinbase, no tax effect');
            else $skip("\"$type\" isn't handled automatically. Add it by hand if it matters");
        }
        return ['txs' => self::tidy($txs), 'skipped' => $skipped, 'source' => 'Coinbase', 'lines' => $lines];
    }
    private static function tidy(array $txs): array { return array_map(function ($t) { return array_filter($t, function ($v) { return $v !== null; }); }, $txs); }

    // ---- Kraken ledgers
    const KRAKEN = ['XBT' => 'BTC', 'XXBT' => 'BTC', 'XDG' => 'DOGE', 'XXDG' => 'DOGE', 'XETH' => 'ETH', 'XETC' => 'ETC', 'XLTC' => 'LTC', 'XMLN' => 'MLN', 'XREP' => 'REP', 'XXLM' => 'XLM', 'XXMR' => 'XMR', 'XXRP' => 'XRP', 'XZEC' => 'ZEC', 'ZGBP' => 'GBP', 'ZUSD' => 'USD', 'ZEUR' => 'EUR', 'ZCAD' => 'CAD', 'ZAUD' => 'AUD', 'ZJPY' => 'JPY', 'ETH2' => 'ETH'];
    public static function krakenAsset(string $a): string
    {
        $a = preg_replace('/\.HOLD$/', '', strtoupper($a));
        $b = preg_replace('/\.(S|M|B|F|P|T)$/', '', $a);
        if ($b !== $a && !isset(self::KRAKEN[$b])) $b = preg_replace('/^(.*[A-Z])\d{2}$/', '$1', $b);
        return self::KRAKEN[$b] ?? $b;
    }
    public static function kraken(array $rows): array
    {
        $h = self::headerIndex($rows, ['refid', 'time', 'type', 'asset', 'amount', 'fee']);
        $txs = $skipped = $groups = []; $mk = self::idMaker('kraken');
        $skip = function ($o, $reason) use (&$skipped) { $skipped[] = ['row' => implode(', ', $o['_row']), 'reason' => $reason]; };
        $base = function ($o) use ($mk) {
            return ['id' => $mk(($o['txid'] ?? '') ?: self::hash(implode('|', $o['_row']))), 'date' => self::parseDate($o['time']), 'wallet' => 'Kraken', 'source' => 'kraken', 'note' => implode(' ', array_filter([$o['type'], $o['subtype'] ?? '']))];
        };
        foreach (self::objects($rows, $h) as $o) {
            if (($o['txid'] ?? null) === '') { $skip($o, 'Pending duplicate row (Kraken lists it again once settled)'); continue; }
            $a = $o['a'] = self::krakenAsset($o['asset']); $n = $o['n'] = self::num($o['amount']); $f = $o['f'] = self::num($o['fee']) ?: 0.0;
            if (!self::parseDate($o['time']) || $n === null) { $skip($o, 'Could not read the date or amount'); continue; }
            $fiat = Engine::isFiat($a); $t = $o['type']; $s = $o['subtype'] ?? '';
            if (in_array($t, ['trade', 'spend', 'receive', 'settled'], true)) $groups['r' . $o['refid']][] = $o;
            elseif ($t === 'deposit' || $t === 'withdrawal') {
                // A reversed deposit is negative and a reversed withdrawal positive, so go by the sign.
                $txs[] = $base($o) + ['type' => $fiat ? 'cash' : 'transfer'] + ($n >= 0 ? ['inAsset' => $a, 'inQty' => $n] : ['outAsset' => $a, 'outQty' => -$n]) + ($f && !$fiat ? ['feeAsset' => $a, 'feeQty' => $f] : []);
            } elseif (($t === 'earn' && ($s === 'reward' || $s === 'airdrop' || ($s === '' && $f))) || in_array($t, ['staking', 'dividend', 'invite bonus'], true) || ($t === 'transfer' && $s === 'airdrop')) {
                if ($n - $f > 0) $txs[] = $base($o) + ['type' => $fiat ? 'cash' : 'income', 'inAsset' => $a, 'inQty' => $n - $f];
                else $skip($o, 'Staking move, no tax effect');
            } elseif (preg_match('/allocation|autoallocat|migration|staking|spot/i', $s) && strpos($s, 'futures') === false) $skip($o, 'Internal move inside Kraken, no tax effect');
            else $skip($o, "\"$t" . ($s ? " / $s" : '') . "\" isn't handled automatically. Add it by hand if it matters");
        }
        foreach ($groups as $g) {
            $legs = array_filter($g, function ($o) { return $o['a'] !== 'KFEE' && ($o['n'] != 0 || $o['f']); });
            $out = array_values(array_filter($legs, function ($o) { return $o['n'] < 0; })); $in = array_values(array_filter($legs, function ($o) { return $o['n'] > 0; }));
            if (count(array_unique(array_column($out, 'a'))) !== 1 || count(array_unique(array_column($in, 'a'))) !== 1) {
                foreach ($legs as $o) $skip($o, 'Trade with unusual legs (dust sweep or missing half). Add it by hand');
                continue;
            }
            $tx = ['note' => 'trade ' . $out[0]['refid']] + $base($out[0]) + ['type' => 'trade', 'outAsset' => $out[0]['a'], 'outQty' => -array_sum(array_column($out, 'n')), 'inAsset' => $in[0]['a'], 'inQty' => array_sum(array_column($in, 'n'))];
            $fo = array_sum(array_column($out, 'f')); $fi = array_sum(array_column($in, 'f'));
            if ($fo) $tx += ['feeAsset' => $tx['outAsset'], 'feeQty' => $fo]; elseif ($fi) $tx += ['feeAsset' => $tx['inAsset'], 'feeQty' => $fi];
            $txs[] = $tx;
            if ($fo && $fi) $skip($in[0], "Second fee of " . self::plain($fi) . " {$tx['inAsset']} not recorded. Edit the trade if it matters");
        }
        return ['txs' => $txs, 'skipped' => $skipped, 'source' => 'Kraken'];
    }

    // ---- CoinTracking trade table
    const CT = ['Type', 'Buy', 'Cur.', 'Sell', 'Fee', 'Exchange', 'Date'];
    /**
     * CoinTracking records amounts with the fee already inside them, so the fee is split back out here.
     * $opts['onTop'] lists exchanges (comma separated) whose rows were entered with the fee on top instead.
     */
    public static function cointracking(array $rows, array $opts = []): array
    {
        $h = self::headerIndex($rows, self::CT); $low = array_map('strtolower', $rows[$h]); $txs = $skipped = []; $mk = self::idMaker('cointracking');
        // "Cur." repeats, so each currency is the column after its amount.
        $at = function ($k) use ($low) { $i = array_search($k, $low, true); return $i === false ? null : $i; };
        $onTop = array_filter(array_map('trim', explode(',', strtolower($opts['onTop'] ?? ''))));
        foreach (array_slice($rows, $h + 1) as $r) {
            $res = self::cointrackingRow($r, $at, $onTop, $opts, $mk);
            if (is_string($res)) $skipped[] = ['row' => implode(', ', $r), 'reason' => $res]; else $txs[] = $res;
        }
        return ['txs' => $txs, 'skipped' => $skipped, 'source' => 'CoinTracking'];
    }
    private static function cointrackingRow(array $r, callable $at, array $onTop, array $opts, callable $mk)
    {
        $g = function ($k, $next = 0) use ($r, $at) { $i = $at($k); return $i === null ? '' : ($r[$i + $next] ?? ''); };
        $date = self::parseDate($g('date'), $opts['order'] ?? 'dmy', 'london');
        if (!$date) return 'Could not read the date';
        $amt = [];
        foreach (['buy', 'sell', 'fee'] as $k) { $c = $g($k); $n = self::num($c); if ($n === null && !in_array($c, ['', '-'], true)) return "\"$c\" isn't a number"; $amt[$k] = [abs($n ?: 0), strtoupper($g($k, 1))]; if ($amt[$k][0] && $amt[$k][1] === '') return 'Amount with no coin'; }
        [[$bq, $ba], [$sq, $sa], [$fq, $fa]] = array_values($amt);
        $type = strtolower($g('type')); $wallet = $g('exchange');
        $note = trim(implode(' ', array_filter([html_entity_decode($g('comment'), ENT_QUOTES, 'UTF-8'), $g('group') !== '' ? '[' . $g('group') . ']' : ''])));
        $tx = ['id' => $mk($g('tx-id') ?: self::hash(implode('|', $r))), 'date' => $date, 'wallet' => $wallet, 'source' => 'cointracking', 'note' => $note];
        if ($fq && !in_array(strtolower($wallet), $onTop, true)) {
            if ($fa === $sa && $sq > $fq) $sq = round($sq - $fq, 12); elseif ($fa === $ba && $bq) $bq = round($bq + $fq, 12);
        }
        if ($bq) $tx += ['inAsset' => $ba, 'inQty' => $bq];
        if ($sq) $tx += ['outAsset' => $sa, 'outQty' => $sq];
        if ($fq) $tx += ['feeAsset' => $fa, 'feeQty' => $fq];
        if (!$bq && !$sq) return 'No amounts on this row';
        if ($bq && $sq) return $tx + ['type' => Engine::isFiat($ba) && Engine::isFiat($sa) ? 'cash' : 'trade'];
        if (Engine::isFiat($bq ? $ba : $sa)) return $tx + ['type' => 'cash'];
        if ($type === 'trade') return $sq ? $tx + ['type' => 'lost', 'valueGbp' => 0.0] : 'Bought for nothing. Add it by hand as income or a gift';
        if (preg_match('/deposit|withdrawal/', $type)) return $tx + ['type' => 'transfer'];
        if (preg_match('/lost|stolen/', $type)) return $sq ? $tx + ['type' => 'lost', 'valueGbp' => 0.0] : 'Loss with no amount sent';
        if ($bq) return preg_match('/gift/', $type) ? $tx + ['type' => 'gift_in'] : (preg_match('/income|staking|mining|minting|masternode|airdrop|reward|bonus|interest|cashback/', $type) && strpos($type, 'non taxable') === false ? $tx + ['type' => 'income'] : "\"{$g('type')}\" isn't handled automatically. Add it by hand if it matters");
        if (preg_match('/gift|donation/', $type)) return $tx + ['type' => 'gift_out'];
        if (preg_match('/spend|other fee/', $type)) return $tx + ['type' => 'spend'];
        return "\"{$g('type')}\" isn't handled automatically. Add it by hand if it matters";
    }

    // ---- Any other CSV, using a column mapping (field => column number)
    public static function guessMapping(array $header): array
    {
        $low = array_map(function ($s) { return strtolower(trim($s)); }, $header); $map = [];
        foreach (self::FIELDS as $k => $f) foreach ($f[1] as $n) {
            $i = array_search($n, $low, true);
            if ($i !== false && !in_array($i, $map, true)) { $map[$k] = $i; break; }
        }
        return $map;
    }
    private static function normType(string $s): ?string
    {
        $s = strtolower(trim($s));
        if ($s === '') return null;
        if (preg_match('/reward|staking|income|airdrop|interest|mining|earn|bonus|cashback/', $s)) return 'income';
        if (strpos($s, 'gift') !== false) return preg_match('/in|received/', $s) ? 'gift_in' : 'gift_out';
        if (preg_match('/spend|payment|purchase of goods/', $s)) return 'spend';
        if (preg_match('/trade|buy|sell|swap|convert|exchange/', $s)) return 'trade';
        if (preg_match('/transfer|deposit|withdraw|send|receive/', $s)) return 'transfer';
        return null;
    }
    public static function mapped(array $rows, int $h, array $map, array $opts = []): array
    {
        $txs = $skipped = []; $name = ($opts['wallet'] ?? '') ?: 'CSV'; $mk = self::idMaker('csv');
        foreach (array_slice($rows, $h + 1) as $r) {
            $res = self::mappedRow($r, $map, $opts, $name, $mk);
            if (is_string($res)) $skipped[] = ['row' => implode(', ', $r), 'reason' => $res]; else $txs[] = $res;
        }
        return ['txs' => $txs, 'skipped' => $skipped, 'source' => $name];
    }
    /** A transaction, or a sentence saying why the row can't be read. */
    private static function mappedRow(array $r, array $map, array $opts, string $name, callable $mk)
    {
        $has = function ($k) use ($map) { return isset($map[$k]) && $map[$k] !== ''; };
        $g = function ($k) use ($r, $map, $has) { return $has($k) ? ($r[$map[$k]] ?? '') : ''; };
        $A = function ($k) use ($g) { return strtoupper(trim($g($k))) ?: null; };
        $N = function ($k) use ($g) { $n = self::num($g($k)); return $n ? abs($n) : null; };
        $date = self::parseDate($g('date'), $opts['order'] ?? 'dmy', $opts['zone'] ?? 'utc');
        if (!$date) return 'Could not read the date';
        foreach (['inQty' => 'inAsset', 'outQty' => 'outAsset', 'qty' => null, 'total' => null, 'feeQty' => null, 'valueGbp' => null] as $q => $a) {
            $c = trim($g($q));
            if ($c !== '' && !preg_match('/^[-–]+$/u', $c) && self::num($c) === null) return '"' . substr($c, 0, 30) . "\" isn't a number";
            if ($c === '' && $a && $has($q) && $g($a) !== '') return $g($a) . ' has no amount';
        }
        $tx = ['id' => $mk(self::hash(implode('|', $r) . $name)), 'date' => $date, 'wallet' => $g('wallet') ?: $name, 'source' => 'csv', 'note' => $g('note')];
        [$inA, $inQ, $outA, $outQ] = [$A('inAsset'), $N('inQty'), $A('outAsset'), $N('outQty')];
        $word = $g('side') ?: $g('type');
        if (!$inQ && !$outQ && $A('asset') && $N('qty')) {
            $out = preg_match('/sell|withdraw|send|sent|spend|gift out/i', $word) || self::num($g('qty')) < 0;
            $isTrade = preg_match('/buy|sell|bought|sold/i', $word); $total = $N('total'); $quote = $A('quote') ?: 'GBP';
            if ($isTrade && !$total) return 'Buy or sell with no total';
            if ($out) { [$outA, $outQ] = [$A('asset'), $N('qty')]; if ($isTrade) [$inA, $inQ] = [$quote, $total]; }
            else { [$inA, $inQ] = [$A('asset'), $N('qty')]; if ($isTrade) [$outA, $outQ] = [$quote, $total]; }
        }
        if (($inQ && !$inA) || ($outQ && !$outA)) return 'Amount with no coin';
        if ($inQ) $tx += ['inAsset' => $inA, 'inQty' => $inQ];
        if ($outQ) $tx += ['outAsset' => $outA, 'outQty' => $outQ];
        if (!$inQ && !$outQ) return 'No amounts on this row';
        $v = self::num($g('valueGbp')); if ($v !== null) $tx['valueGbp'] = abs($v);
        if ($N('feeQty')) {
            $fa = $A('feeAsset') ?: ($has('feeAsset') ? null : 'GBP');
            if (!$fa) return 'Fee with no coin';
            $tx += ['feeQty' => $N('feeQty'), 'feeAsset' => $fa];
        }
        $type = self::normType($g('type'));
        if ($inQ && $outQ) $type = Engine::isFiat($inA) && Engine::isFiat($outA) ? 'cash' : ($type === 'transfer' && $inA === $outA ? 'transfer' : 'trade');
        elseif (Engine::isFiat($inQ ? $inA : $outA)) $type = 'cash';
        elseif ($type === 'trade') {
            if (!isset($tx['valueGbp'])) return 'Trade with only one side and no GBP value';
            $tx += $inQ ? ['outAsset' => 'GBP', 'outQty' => $tx['valueGbp']] : ['inAsset' => 'GBP', 'inQty' => $tx['valueGbp']];
        } elseif (!$type) $type = 'transfer';
        if ((($type === 'income' || $type === 'gift_in') && !$inQ) || (($type === 'spend' || $type === 'gift_out') && !$outQ)) return '"' . $g('type') . "\" doesn't match the direction of the amount";
        return $tx + ['type' => $type];
    }
}
