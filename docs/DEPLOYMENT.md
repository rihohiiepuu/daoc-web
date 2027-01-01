# Deployment handoff

Follow the [setup guide](../README.md) for copy commands, access checks, snapshot alternative and troubleshooting. Run its commands from the standalone daoc-web checkout on the game host. The game source checkout on the developer machine is separate.

## External game server

The owner reports that the external game server can pull committed changes from this repository. Test changes on the private VM first. Before updating the external server, check whether it serves files from the checkout or requires a separate install after pulling. Its paths, access rules and collector setup are unverified.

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

The [optional history collector](../README.md#optional-bot-history) has separate installation steps and units. Update its CLI script separately when deploying collector changes. Its default state directory is `/var/lib/daoc-history`. Installation on both hosts remains unverified.

## Known deployment issue

The owner verified saved database access after adding a traversal ACL on `/home/riho`. File permissions on the database alone did not allow the PHP worker to reach it. Check each component with `sudo -u www-data namei -l /home/riho/daoc/server/data/opendaoc.sqlite3.db`. Recheck the WAL and shared-memory files after a database restart. Do not copy a running SQLite database with a plain file copy.

## Updating a copy-based installation

1. Review the diff and run the [local checks](ARCHITECTURE.md). Keep a copy of the previous deployed code and any local NGINX edits outside the web root.
2. For saved pages, repeat the README file installs. For a live installation, inspect the service account and paths before running `sudo sh ./install-live.sh` from the trusted checkout. It overwrites web assets and collector units, enables the timer and runs a collection. It leaves NGINX configuration unchanged.
3. Validate changed NGINX configuration before reload. Check the saved overview, bot detail and Live separately. An active timer alone does not confirm a healthy socket. Check the timestamp, status and [collector failure indicators](ADMIN-PROTOCOL.md).
4. If needed, restore the previous application files and units, reload systemd after unit changes, and recheck the pages. Stopping the timer leaves a snapshot that will age out. Use `/?page=overview` for direct access to saved data.
