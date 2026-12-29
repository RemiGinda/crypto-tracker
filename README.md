# Crypto Tracker

A private crypto portfolio tracker for UK tax: holdings, capital gains with HMRC's same-day, 30-day and pooling rules, staking income, a Self Assessment report with box numbers, and imports from Crypto.com, Coinbase, Kraken and CoinTracking. Plain PHP and one SQLite file. Nothing to build.

**This repository holds the code only.** It has no transactions, wallet addresses, API keys or server settings, so it can't bring your records back by itself. Keep a downloaded backup (Settings, Download backup) somewhere safe as well.

## Run it on a PC with XAMPP

You need PHP 7.4 or newer with `pdo_sqlite`, `curl`, `openssl` and `iconv`.

1. Put this folder in `C:\xampp\htdocs` as `portfolio`.
2. Start Apache in the XAMPP Control Panel. MySQL isn't needed.
3. Open http://localhost/portfolio. An empty database is made in `data` the first time.

For your own settings, copy `config.local.example.php` to `config.local.php`. Git ignores that file.

## Run it on a server

See [server/README.md](server/README.md). It opens only over Tailscale, and only for your sign-in.

## Get your records back

1. Install the app as above. It starts empty.
2. Open Settings, choose the `portfolio-backup-….json` file you downloaded, and press **Restore this file**.
3. Check the transaction count and totals.

If you have a `.sqlite` copy instead, on a PC stop Apache and save it as `data\portfolio.sqlite`. On a server, use `sudo crypto-tracker-restore /path/to/file.sqlite`.

The downloaded backup leaves out some things, so set these again after restoring one:

- **Staking wallets.** Add each address again on the Staking wallet page. The first sync shows what it finds before adding anything, and recognises payments already in your list. Do the same for watched wallets on the New transactions page. Anything you had left out is asked about again.
- **The Etherscan API key.** It's in no backup of either kind. Get it from your Etherscan account.
- **Tax years already reported.** If you have never marked or unmarked a year on the Tax page, the backup doesn't hold the list. Set `reported_years` in `config.local.php`, or mark the years on the Tax page. Do this **before** syncing a staking wallet, because it stops new income being added to a reported year without asking you.

## Before you commit

Never commit `config.local.php`, anything in `data`, backups, statements or keys. `.gitignore` covers the usual names, but check `git status` first.
