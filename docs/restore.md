# Get your records back

1. Install the app, [on a PC](../README.md#install) or [on a server](../server/README.md). It starts empty.
2. Open Settings, choose the `portfolio-backup-….json` file you downloaded, and press **Restore this file**.
3. Check the transaction count and totals.

If you have a `.sqlite` copy instead, on a PC stop Apache and save it as `data\portfolio.sqlite`. On a server, use `sudo crypto-tracker-restore /path/to/file.sqlite`.

## Set these again

The downloaded backup leaves out some things, so set these again after restoring one:

- **Staking wallets.** Add each address again on the Staking wallet page. The first sync shows what it finds before adding anything, and recognises payments already in your list. Do the same for watched wallets on the New transactions page. Anything you had left out is asked about again.
- **The Etherscan API key.** It's in no backup of either kind. Get it from your Etherscan account.
- **Tax years already reported.** If you have never marked or unmarked a year on the Tax page, the backup doesn't hold the list. Set `reported_years` in `config.local.php`, or mark the years on the Tax page. Do this **before** syncing a staking wallet, because it stops new income being added to a reported year without asking you.
