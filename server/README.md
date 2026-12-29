# The tracker on a server

For Ubuntu or Debian. It opens only on devices signed in to your Tailscale, and only for your sign-in. On the server it uses port 18080, which only that machine can reach. Tailscale passes requests on to it.

In the commands below, `myserver` stands for your server's name in your SSH settings.

## Install or update

Install Tailscale on the server and sign in first. An update never overwrites the server's records.

1. Pack it up on your PC. In PowerShell, from the folder this repository is in:

       tar -czf $HOME\tracker.tgz index.php config.php assets lib server
       scp $HOME\tracker.tgz myserver:

2. Install it on the server:

       mkdir -p tracker && tar -xzf tracker.tgz -C tracker
       sudo bash tracker/server/setup.sh

   It finishes with a list of checks and your address. Everything should say `ok`.

3. Delete the packed copies: `tracker.tgz` on the PC, and on the server `rm -rf tracker tracker.tgz`.

A first install starts empty. To start with records, restore a downloaded backup on the Settings page, or put a database called `portfolio.sqlite` in the `tracker` folder before running `setup.sh`.

Settings you can put before `bash`, as in `sudo TRACKER_PORT=8445 bash tracker/server/setup.sh`:

| Setting | What it does |
| --- | --- |
| `TRACKER_PORT` | The port in your address. Needed if Tailscale Serve already runs another app here. **Check with `tailscale serve status` that the port is free first**, or you replace that app's address. |
| `TRACKER_USER` | Your Tailscale sign-in name, if the server has a Tailscale tag. |
| `TRACKER_REPORTED` | Tax years already reported to HMRC, each by the year it starts in, such as `2020,2021`. Later updates keep it. |

## Moving from a PC

Two live copies would split your records. After moving, make `config.local.php` on the PC return only the new address:

    <?php return ['moved_to' => 'https://your-server.your-tailnet.ts.net'];

The PC copy then shows only a link. Delete that file to undo it.

## Network rules

- The tracker needs no open ports, so don't add firewall rules for it.
- Never run `tailscale funnel` for the tracker. That's the public version of what the script uses.

## Backups

- The server makes a full copy after every transaction you add, edit, delete, import or restore, and one a day for anything else that changed. They're in `/var/lib/crypto-tracker/backups`.
- It keeps the newest 50, the last of each day for 90 days, and the last of each month for good.
- **Those copies are lost if the server is.** Download backup is the copy that survives.

To go back to an earlier point, use Restore on the Settings page with a downloaded file, or on the server:

    sudo crypto-tracker-restore

## Check everything again

    sudo bash /opt/crypto-tracker/check.sh

## Staking wallet

The Staking wallet page (from Settings) reads income from your Ethereum validator through the Etherscan API. `crypto-tracker-sync.timer` runs `sync-wallet.php` every 6 hours, which leaves out any wallet whose first sync hasn't been approved on that page. The API key is in `/var/lib/crypto-tracker/etherscan.key` (a further wallet can have its own, `etherscan-2.key` and so on), not in the database or its backups. See the log with `journalctl -u crypto-tracker-sync`.

## New transactions

The New transactions page (a link on Transactions) reads the wallets you choose to watch, in the same 6-hour run and with the same API key. Each transaction it finds waits for an answer, and nothing is recorded before that.
