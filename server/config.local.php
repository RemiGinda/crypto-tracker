<?php
// Settings for the server only. Written by setup.sh; the other settings are in config.php.
return [
    'database' => '/var/lib/crypto-tracker/portfolio.sqlite',
    // Requests arrive through Tailscale on this machine, so this stays on.
    'local_only' => true,
    'hosts' => ['@HOST@'],
    'users' => ['@USER@'],
    'reported_years' => [@REPORTED@],
    'backup_dir' => '/var/lib/crypto-tracker/backups',
];
