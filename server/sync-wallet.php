<?php
// Adds new staking income, and looks for other new transactions in the wallets you watch, which wait for your answer. Run by crypto-tracker-sync.timer. Leaves out any wallet that isn't set up or whose first sync hasn't been approved.
// One wallet at a time, so together they stay within Etherscan's limits.
if (PHP_SAPI !== 'cli') exit;
$root = $argv[1] ?? dirname(__DIR__);
foreach (['helpers', 'Engine', 'Store', 'Backup', 'Prices', 'Staking', 'Activity'] as $f) require "$root/lib/$f.php";
$config = require "$root/config.php";
if (!is_file($config['database'])) { fwrite(STDERR, "No database at {$config['database']}.\n"); exit(1); }
$store = new Store($config['database'], $config['reported_years']); $all = array_filter(Staking::all($store), function ($s) { return $s->ready() && $s->info()['auto']; });
$act = new Activity($store); $watch = $act->watched() && $act->hasKey();
if (!$all && !$watch) { echo "Not set up yet.\n"; exit; }
$n = $ask = $failed = 0;
foreach ($all as $s) {
    try { $n += $s->sync(); } catch (StakingError $e) { fwrite(STDERR, $s->name() . ': sync failed. ' . $e->getMessage() . "\n"); $failed = 1; }
    $ask += $s->count('ask');
}
if ($n) { $store->set('changedAt', time()); (new Backup($config))->run($store); }
if ($watch) try { $act->sync(); } catch (StakingError $e) { fwrite(STDERR, 'New transactions: check failed. ' . $e->getMessage() . "\n"); $failed = 1; }
echo "Added $n, waiting for an answer: $ask staking, {$act->count('ask')} new transactions\n";
exit($failed);
