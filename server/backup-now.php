<?php
// Daily catch-up: backs up anything the after-each-change backups don't cover, such as settings and looked-up prices,
// and retries if the last one failed. Run by crypto-tracker-daily.timer.
if (PHP_SAPI !== 'cli') exit;
$root = $argv[1] ?? dirname(__DIR__);
foreach (['helpers', 'Store', 'Backup'] as $f) require "$root/lib/$f.php";
$config = require "$root/config.php";
$b = new Backup($config);
if (!$b->on()) { fwrite(STDERR, "backup_dir isn't set.\n"); exit(1); }
clearstatcache();
if (!is_file($config['database'])) { fwrite(STDERR, "No database at {$config['database']}.\n"); exit(1); }
$store = new Store($config['database']);
if ($b->last() >= filemtime($config['database']) && $store->get('backupError', '') === '') { echo "Nothing new to back up.\n"; exit; }
if (!$b->run($store)) { fwrite(STDERR, "Backup failed: " . $store->get('backupError') . "\n"); exit(1); }
echo 'Backed up: ' . $b->files()[0] . "\n";
