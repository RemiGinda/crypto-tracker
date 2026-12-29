<div align="center">

<img src="assets/icon.svg" width="96" alt="">

# Crypto Tracker

**A private crypto portfolio and UK tax tracker that you run yourself.**

Plain PHP and one SQLite file. No account, no build step.

[Screenshots](#screenshots) · [Features](#features) · [Install](#install) · [Records and backups](#records-and-backups) · [Licence](#licence)

</div>

<img src="docs/screenshots/overview.png" alt="Overview page with sample data: portfolio value, gains and tax-free allowance above a chart of value over time, with a strip for picking the period">

It keeps every trade, reward and transfer in one place, shows what your coins are worth, and works out capital gains with HMRC's matching rules, so the figures are ready when a tax return is due.

> [!IMPORTANT]
> This isn't tax advice. It's a personal project that can be wrong or out of date. Check the figures against HMRC's guidance or with an accountant before you use them.

## Screenshots

All of these show a made-up portfolio with made-up prices.

<table>
<tr>
<td width="50%" valign="top"><img src="docs/screenshots/transactions.png" alt="Transactions page: search, import and export buttons above a list of trades and rewards"><br><b>Transactions.</b> Search, filter, import and export.</td>
<td width="50%" valign="top"><img src="docs/screenshots/staking.png" alt="Staking rewards page: income in ETH and pounds by tax year"><br><b>Staking rewards.</b> Validator income by tax year.</td>
</tr>
<tr>
<td width="50%" valign="top"><img src="docs/screenshots/tax.png" alt="Tax page: capital gains summary, a What if I sell calculator and income for the year"><br><b>Tax.</b> Gains, allowance, estimated tax and "What if I sell?".</td>
<td width="50%" valign="top"><img src="docs/screenshots/report.png" alt="Self Assessment report: capital gains figures listed against box numbers 13.1 to 13.8"><br><b>Self Assessment report.</b> Each figure beside its box number.</td>
</tr>
<tr>
<td width="50%" valign="top"><img src="docs/screenshots/import.png" alt="Import page: a box to drop a CSV file into, with notes on exporting your full history first"><br><b>Import.</b> Drop in a CSV. Rows already there are skipped.</td>
<td width="50%" valign="top"><img src="docs/screenshots/private.png" alt="Overview page in private mode, with every amount shown as dots"><br><b>Private mode.</b> One click hides your figures.</td>
</tr>
<tr>
<td colspan="2"><img src="docs/screenshots/holdings.png" alt="Top holdings panel: a bar and table with each coin's 24-hour change, value and share"><br><b>Top holdings.</b> Each coin's share and how it moved today.</td>
</tr>
</table>

## Features

**Portfolio**
- **Live prices**, with the overview in pounds, US dollars or Polish zloty. Tax figures stay in pounds.
- **Chart zoom.** Drag across the strip or pick 1M, 3M, 1Y or All, and see how the value changed apart from money added or taken out.
- **Private mode.** The eye button hides your figures on every page.
- **Light and dark themes**, and a sample portfolio to try first.

**Tax**
- **HMRC's matching rules:** same day, then 30 days, then the pool.
- **Self Assessment report.** A printable guide that puts a year's figures against the SA100 and SA108 boxes, with the workings. Nothing is sent to HMRC. Box numbers cover 2022/23 to 2025/26.
- **What if I sell?** See the gain and tax before you do it.

**Getting transactions in**
- **CSV imports** from Crypto.com, Coinbase, Kraken and CoinTracking. For any other file, you match up the columns.
- **Staking sync.** Reads an Ethereum validator's income through Etherscan and values it on the day it arrived.
- **New transactions.** Watches the Ethereum wallets you choose and asks what each new transaction was. Nothing is recorded until you answer. It suggests answers where it can, for example for USDC, USDT and TGBP transfers or Morpho rewards paid through Merkl.

## Install

You need PHP 7.4 or newer with `pdo_sqlite`, `curl`, `openssl` and `iconv`. On a Windows PC with XAMPP:

1. Put this folder in `C:\xampp\htdocs` as `portfolio`.
2. Start Apache in the XAMPP Control Panel. MySQL isn't needed.
3. Open http://localhost/portfolio. An empty database is made in `data` the first time.

For your own settings, copy `config.local.example.php` to `config.local.php`. Git ignores that file.

**On a server:** [server/README.md](server/README.md) sets it up on Ubuntu or Debian, reachable only over Tailscale and only for your sign-in.

## Records and backups

- **Your records stay on your machine,** in one SQLite file. The app goes online for prices, exchange rates and, if you turn it on, the wallets you ask it to read on Etherscan.
- **This repository is code only.** It has no transactions, wallet addresses, API keys or server settings, so it can't bring your records back by itself.
- **Keep your own copy.** Use Settings, Download backup, and store the file somewhere safe. A server install also makes a copy after every change.

To restore, or to see what a backup leaves out, read [Get your records back](docs/restore.md).

## Before you commit

Never commit `config.local.php`, anything in `data`, backups, statements or keys. `.gitignore` covers the usual names, but check `git status` first.

## Credits

Prices come from [CoinGecko](https://www.coingecko.com), Coinbase and [DefiLlama](https://defillama.com), and wallet data from [Etherscan](https://etherscan.io/). Coin icons are listed in [docs/third-party.md](docs/third-party.md). This project isn't connected to HMRC or to any company named here.

## Licence

[MIT](LICENSE). You can use, change and share the code if you keep the notice. The coin icons have [their own terms](docs/third-party.md).
