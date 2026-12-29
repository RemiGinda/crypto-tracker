<?php
/** Made-up sample portfolio with made-up prices, so you can look around offline. Never saved. */
class Demo
{
    public static function data(string $today): array
    {
        $base = ['BTC' => [24000, 62000], 'ETH' => [1500, 2500], 'SOL' => [18, 120], 'ADA' => [0.28, 0.55]];
        $n = 1000; $start = Engine::addDays($today, -$n); $s = 11; $prices = $txs = [];
        $rnd = function () use (&$s) { return ($s = $s * 16807 % 2147483647) / 2147483647; };
        foreach ($base as $a => [$from, $to]) {
            $walk = [0.0];
            for ($i = 1; $i <= $n; $i++) $walk[] = end($walk) + ($rnd() - 0.5) * 0.044;
            for ($i = 0; $i <= $n; $i++) $prices[$a][Engine::addDays($start, $i)] = $from * pow($to / $from, $i / $n) * exp($walk[$i] - end($walk) * $i / $n);
        }
        $day = function ($i) use ($start) { return Engine::addDays($start, $i); };
        $P = function ($a, $i) use ($prices, $day) { return $prices[$a][$day($i)]; };
        $add = function ($i, $t) use (&$txs, $day) { $txs[] = $t + ['id' => 'demo:' . count($txs), 'type' => 'trade', 'date' => $day($i) . 'T12:00:00.000Z', 'wallet' => 'Sample exchange', 'note' => '']; };
        $buy = function ($i, $a, $gbp) use ($add, $P) { $add($i, ['inAsset' => $a, 'inQty' => round($gbp / $P($a, $i), 5), 'outAsset' => 'GBP', 'outQty' => $gbp, 'feeAsset' => 'GBP', 'feeQty' => round($gbp * 0.004, 2)]); };
        $sell = function ($i, $a, $q) use ($add, $P) { $v = round($q * $P($a, $i), 2); $add($i, ['outAsset' => $a, 'outQty' => $q, 'inAsset' => 'GBP', 'inQty' => $v, 'feeAsset' => 'GBP', 'feeQty' => round($v * 0.004, 2)]); };
        for ($i = 0; $i < 18; $i++) $buy(10 + $i * 45, 'BTC', 250);
        for ($i = 0; $i < 10; $i++) $buy(25 + $i * 60, 'ETH', 300);
        $buy(120, 'SOL', 600); $buy(300, 'SOL', 500); $buy(80, 'ADA', 700);
        for ($i = 0; $i < 12; $i++) $add(200 + $i * 30, ['type' => 'income', 'inAsset' => 'ETH', 'inQty' => 0.0021, 'wallet' => 'Sample wallet', 'note' => 'Staking reward']);
        $add(640, ['outAsset' => 'ADA', 'outQty' => 900, 'inAsset' => 'SOL', 'inQty' => round(900 * $P('ADA', 640) / $P('SOL', 640), 4), 'note' => 'Swap']);
        $sell(700, 'BTC', 0.03); $sell(820, 'SOL', 12); $sell(935, 'SOL', 10); $sell(960, 'ETH', 0.6); $buy(972, 'ETH', 400); $sell(988, 'BTC', 0.02);
        $live = [];
        foreach ($base as $a => $_) $live[$a] = ['gbp' => $P($a, $n), 'ch' => ($P($a, $n) / $P($a, $n - 1) - 1) * 100];
        return ['txs' => $txs, 'prices' => $prices, 'live' => $live, 'liveAt' => time()];
    }
}
