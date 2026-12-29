<?php
const TYPES = ['trade' => 'Trade', 'income' => 'Income or reward', 'cashback' => 'Cashback or rebate', 'transfer' => 'Transfer between my wallets', 'spend' => 'Spent', 'gift_out' => 'Gift given', 'gift_in' => 'Gift received', 'lost' => 'Lost or worthless', 'unclaimed' => 'Lost, tax loss not claimed', 'cash' => 'Cash in or out'];
const RULES = ['same-day' => 'Same day', '30-day' => 'Bought back within 30 days', 'pool' => 'Pool average', 'missing' => 'No purchase found'];

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function gbp(?float $n, int $dp = 2): string { return $n === null ? '–' : ($n < -0.004 ? '−' : '') . '£' . number_format(abs($n), $dp); }
function signed(float $n): string { return ($n > 0.004 ? '+' : '') . gbp($n); }
function sig(float $n, int $figs, int $maxDp): string
{
    if ($n == 0) return '0';
    $dp = max(0, min($maxDp, $figs - 1 - (int)floor(log10(abs($n)))));
    $s = number_format($n, $dp);
    return $dp ? rtrim(rtrim($s, '0'), '.') : $s;
}
function qty(?float $n): string { return $n === null ? '' : sig($n, 10, 8); }
function price(?float $n): string { return $n === null ? '–' : ($n >= 1 ? gbp($n) : '£' . sig($n, 4, 12)); }
/** Shows pound amounts in the chosen currency, all at one current rate. Records, prices and tax are always in pounds. */
class Currency
{
    const ALL = ['gbp' => ['£', 'British pounds'], 'usd' => ['$', 'US dollars'], 'pln' => ['zł', 'Polish złoty']];
    public $code, $rate;
    public function __construct(string $code = 'gbp', float $rate = 1.0) { $this->code = $code; $this->rate = $rate; }
    private function sign(string $pounds): string { return $this->code === 'gbp' ? $pounds : ($this->code === 'usd' ? str_replace('£', '$', $pounds) : str_replace('£', '', $pounds) . ($pounds === '–' ? '' : "\u{a0}zł")); }
    private function to(?float $gbp): ?float { return $gbp === null ? null : $gbp * $this->rate; }
    public function money(?float $gbp, int $dp = 2): string { return $this->sign(gbp($this->to($gbp), $dp)); }
    public function signed(float $gbp): string { return $this->sign(signed($this->to($gbp))); }
    public function price(?float $gbp): string { return $this->sign(price($this->to($gbp))); }
}
function pct(?float $n): string { return $n === null || !is_finite($n) ? '–' : ($n > 0 ? '+' : ($n < 0 ? '−' : '')) . number_format(abs($n), 1) . '%'; }
function tone(?float $n): string { return $n > 0.004 ? 'good' : ($n < -0.004 ? 'bad' : ''); }
function dmy(string $day): string { return gmdate('j M Y', strtotime($day . ' 12:00:00 UTC')); }
function amount($q, $a): string { return $a ? ($a === 'GBP' ? gbp($q) : qty($q) . ' ' . e($a)) : ''; }
/** Marks a figure that private mode hides. For what's shown on a page only, never for form values or downloads. */
function pv(string $html): string { return $html === '' ? '' : '<span class="pv"><span>' . $html . '</span></span>'; }
function pgbp(?float $n, int $dp = 2): string { return pv(gbp($n, $dp)); }
function psigned(float $n): string { return pv(signed($n)); }
function pqty(?float $n): string { return pv(qty($n)); }
function pamount($q, $a): string { return $a ? ($a === 'GBP' ? pgbp($q) : pqty($q) . ' ' . e($a)) : ''; }
/** Escapes free text, such as a note, and marks every number in it. */
function hush(string $s): string
{
    $p = preg_split('/([£$€]?\d[\d.,]*)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE); if ($p === false) return pv(e($s));
    foreach ($p as $i => $x) $p[$i] = $i % 2 ? pv(e($x)) : e($x);
    return implode('', $p);
}
function plural(int $n, string $one, string $many): string { return $n . ' ' . ($n === 1 ? $one : $many); }
function clip(string $s, int $n): string { return preg_match('/^.{0,' . $n . '}/us', $s, $m) ? $m[0] : ''; }
function url(array $q): string { return 'index.php?' . http_build_query($q); }
function csrf(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }
/** A button that posts one action. */
function act(string $do, string $label, string $class = 'btn', array $extra = [], string $attr = ''): string
{
    $h = ''; foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return '<form method="post" action="index.php" class="inline">' . csrf() . '<input type="hidden" name="do" value="' . e($do) . '">' . $h . "<button class=\"$class\" $attr>$label</button></form>";
}
function select(string $name, array $opts, $value, string $attr = ''): string
{
    $h = "<select name=\"$name\" $attr>";
    foreach ($opts as $k => $v) $h .= '<option value="' . e($k) . '"' . ((string)$k === (string)$value ? ' selected' : '') . '>' . e($v) . '</option>';
    return $h . '</select>';
}
function send_csv(string $name, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $name . '"');
    echo "\xEF\xBB\xBF"; // so Excel reads £ and accents correctly
    foreach ($rows as $r) echo implode(',', array_map(function ($c) {
        if (is_float($c)) return json_encode($c, JSON_PRESERVE_ZERO_FRACTION) === false ? '' : rtrim(rtrim(sprintf('%.12F', $c), '0'), '.');
        $s = (string)$c;
        if (!is_int($c) && preg_match('/^[=+\-@\t]/', $s)) $s = "'" . $s; // stop spreadsheets running imported text as a formula
        return preg_match('/[",\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
    }, $r)) . "\r\n";
}
