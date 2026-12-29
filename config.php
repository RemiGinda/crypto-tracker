<?php
// Settings you might want to change. Everything else is on the Settings page.
// A file called config.local.php next to this one can override any of them, so updating the app never touches a server's own settings.
return (is_file(__DIR__ . '/config.local.php') ? require __DIR__ . '/config.local.php' : []) + [
    // Where your transactions are stored. A folder outside htdocs works too, e.g. 'C:/Users/you/Documents/portfolio.sqlite'
    'database' => __DIR__ . '/data/portfolio.sqlite',

    // XAMPP answers other devices on your network by default. true limits this app to the computer it runs on.
    'local_only' => true,

    // Names this app may be opened under. Add yours if you set up a virtual host.
    'hosts' => ['localhost', '127.0.0.1', '[::1]'],

    // On a server behind Tailscale Serve: the Tailscale sign-in names allowed to open it. Leave empty on your own computer.
    'users' => [],

    // A folder for automatic backups after every change. Empty turns them off.
    'backup_dir' => '',

    // Tax years you've already reported to HMRC, each by the year it starts in: [2020, 2021] means 2020/21 and 2021/22.
    // Only the starting point. Once you mark or unmark a year on the Tax page, that list is used instead.
    'reported_years' => [],

    // Once the tracker lives somewhere else, put its address here. This copy then only shows a link, so records can't end up in two places.
    'moved_to' => '',
];
