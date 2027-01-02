# Deployment handoff

Follow the [setup guide](../README.md) for copy commands, access checks, snapshot alternative and troubleshooting. Run its commands from the standalone daoc-web checkout on the game host. The game source checkout on the developer machine is separate.

## External game server

The owner reports that the external game server can pull committed changes from this repository. Test changes on the private VM first. Before updating the external server, check whether it serves files from the checkout or requires a separate install after pulling. On Blackview the owner showed a checkout at `/var/www/daoc-web` and an NGINX site file with `DAOC_DB=/srv/daoc/instances/classic-bots/data/opendaoc.sqlite3.db`. The shipped VM path under `/home/riho` failed here. Preserve the host-specific systemd drop-ins when updating units. Check both with `systemctl cat daoc-webui.service daoc-history.service --no-pager`.

The Live override uses `User=daoc`, `Group=daoc-web`, `SupplementaryGroups=daoc` and the instance's `run/admin.sock`. The corresponding history override in `/etc/systemd/system/daoc-history.service.d/override.conf` should contain:

```ini
[Service]
User=daoc
Group=daoc-web
SupplementaryGroups=daoc
ExecStart=
ExecStart=/usr/bin/php /usr/local/lib/daoc-webui/history.php /srv/daoc/instances/classic-bots/data/opendaoc.sqlite3.db /var/lib/daoc-history/bots.sqlite3
```

The owner confirmed that `daoc-web` can read the history file and cannot write it. Verify repeated collections separately in **Bot diagnostics → View progression history**. Check that the latest timestamp advances and the bot count matches the non-retired roster.

## Private Ubuntu test VM

| Purpose | Existing layout |
|---|---|
| Dashboard | `http://192.168.122.180:8080/` on the private VM, admin host seen at `192.168.122.1` |
| PHP runtime | PHP 8.3 FPM, user and group `www-data`, socket `/run/php/php8.3-fpm.sock` |
| Application | `/var/www/webui`, with NGINX root `/var/www/webui/public` |
| Game owner and directory | `riho`, `/home/riho/daoc/server` |
| FastCGI `DAOC_DB` | `/home/riho/daoc/server/data/opendaoc.sqlite3.db` |
| Optional `DAOC_CONFIG` | `/home/riho/daoc/server/config/serverconfig.xml`, requires SimpleXML |
| Collector input | `/home/riho/daoc/server/run/admin.sock` |
| Collector output | `/run/daoc-webui/state.json`, override the PHP reader with `DAOC_LIVE` if relocating |
| Optional units | `daoc-webui.timer` and `daoc-webui.service`, CLI script at `/usr/local/lib/daoc-webui/export.php` |

The repository example listens on loopback. Keep the existing private listener and access restrictions when updating the VM. The dashboard has no login screen. Confirm the effective configuration before exposing a listener.

The [optional history collector](../README.md#optional-bot-history) has separate installation steps and units. Update its CLI script separately when deploying collector changes. Its default state directory is `/var/lib/daoc-history`. Installation on the VM remains unverified.

## History unavailable

Check the history timer separately from Live. Run these read-only commands on the dashboard host, substituting the PHP-FPM user and history path if customized. On Blackview use `daoc-web` in place of `www-data`.

```sh
systemctl list-timers --all daoc-history.timer --no-pager
sudo journalctl -u daoc-history.service -n 10 --no-pager
sudo -u www-data namei -l /var/lib/daoc-history/bots.sqlite3
sudo -u www-data php -r '
$db = new SQLite3("/var/lib/daoc-history/bots.sqlite3", SQLITE3_OPEN_READONLY);
$db->enableExceptions(true);
if ($db->querySingle("PRAGMA application_id") !== 0x44414F43) exit("Missing history identifier\n");
print_r($db->querySingle("SELECT count(*) AS samples, max(at) AS latest_unix FROM samples", true));'
```

If the file is empty, check the first failed service run. If the identifier is missing, verify the collector destination and FastCGI `DAOC_HISTORY` before making changes. If this check succeeds but the page fails, compare PHP-FPM permissions and paths with the CLI. Keep the existing file intact while investigating.

## Known deployment issue

The owner verified saved database access after adding a traversal ACL on `/home/riho`. File permissions on the database alone did not allow the PHP worker to reach it. Check each component with `sudo -u www-data namei -l /home/riho/daoc/server/data/opendaoc.sqlite3.db`. Recheck the WAL and shared-memory files after a database restart. Do not copy a running SQLite database with a plain file copy.

## Updating a copy-based installation

1. Review the diff and run the [local checks](ARCHITECTURE.md). Keep a copy of the previous deployed code and any local NGINX edits outside the web root.
2. For saved pages, repeat the README file installs. For a live installation, inspect the service account and paths before running `sudo sh ./install-live.sh` from the trusted checkout. It overwrites web assets and collector units, enables the timer and runs a collection. It leaves NGINX configuration unchanged.
3. Validate changed NGINX configuration before reload. Check the saved overview, bot detail and Live separately. An active timer alone does not confirm a healthy socket. Check the timestamp, status and [collector failure indicators](ADMIN-PROTOCOL.md).
4. If needed, restore the previous application files and units, reload systemd after unit changes, and recheck the pages. Stopping the timer leaves a snapshot that will age out. Use `/?page=overview` for direct access to saved data.
