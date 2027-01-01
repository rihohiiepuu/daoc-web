# DAoC dashboard

For development in this standalone repository, start with [AGENTS.md](AGENTS.md) and the [handoff and roadmap](docs/ROADMAP.md). See the [deployment notes](docs/DEPLOYMENT.md) for the existing VM.

The saved pages read the running server's SQLite database directly in read-only mode. They show the latest committed saves. The optional [Live page](#live-game-view) polls the running game through a separate collector. Neither setup requires a game server restart.

## Ubuntu setup with NGINX and PHP 8.3

Run these commands from the daoc-web repository root on the game host. This example uses game user `riho`, PHP-FPM user `www-data` and an initialized game database at `/home/riho/daoc/server/data/opendaoc.sqlite3.db`. Adjust the paths and users throughout for another installation.

### 1. Install the dashboard

```sh
sudo apt install nginx php8.3-fpm php8.3-cli php8.3-sqlite3 acl
sudo install -d -m 0755 /var/www/webui /var/www/webui/public
sudo install -m 0644 ./game.php ./live.php ./diagnostics.php /var/www/webui/
sudo install -m 0644 ./public/index.php ./public/style.css ./public/table.js /var/www/webui/public/
sudo systemctl enable --now php8.3-fpm nginx
```

Only `/var/www/webui/public` is served. Keep the database, backups, server configuration and collector outside the web root. PHP-FPM needs read access to the code.

### 2. Grant database access

Check the path as the PHP-FPM user. A file can be readable by everyone and still be unreachable if a parent directory blocks traversal.

```sh
db=/home/riho/daoc/server/data/opendaoc.sqlite3.db
sudo -u www-data namei -l "$db"
```

On this installation, `/home/riho` blocked access. This command grants traversal without granting permission to list the home directory. It also makes other readable files under known paths reachable, so review their permissions.

```sh
sudo setfacl -m u:www-data:--x /home/riho
```

If other directories block traversal, apply the same ACL only to those directories. For database files that need read access, run the following in the same shell.

```sh
for file in "$db" "$db-wal" "$db-shm"; do
    if [ -f "$file" ]; then
        sudo setfacl -m u:www-data:r-- "$file"
    fi
done
```

SQLite can recreate the WAL and shared-memory files. Recheck permissions if access breaks after a restart. Keep the database directory read-only for PHP. A [snapshot](#optional-database-snapshot) is another option if the live files cannot be shared.

### 3. Verify access before configuring NGINX

```sh
sudo -u www-data php8.3 -r '
$path = "/home/riho/daoc/server/data/opendaoc.sqlite3.db";
var_dump(is_file($path), is_readable($path));
$db = new SQLite3($path, SQLITE3_OPEN_READONLY);
$db->enableExceptions(true);
echo "Bots: ", $db->querySingle("SELECT COUNT(*) FROM offline_world_bots"), PHP_EOL;
'
```

Expect two `bool(true)` lines and the saved roster count, for example `Bots: 900`. If both checks return false, verify the filename and repeat the directory check in step 2.

### 4. Configure NGINX

For a new installation, copy the [example](nginx.conf.example). If you already have a working server block on port 8080, edit that block in place and skip the copy.

```sh
sudo install -m 0644 ./nginx.conf.example /etc/nginx/conf.d/daoc.conf
```

The example binds to [localhost](http://127.0.0.1:8080/) by default. For the existing private VM setup, replace the listener and server name with the following lines inside the server block. The access rules limit requests to the admin host at `192.168.122.1`. Substitute your own addresses if needed.

```nginx
listen 192.168.122.180:8080;
server_name 192.168.122.180;
allow 192.168.122.1;
deny all;
```

There is no built-in authentication. Keep the dashboard private. Use an SSH tunnel or authenticated HTTPS for access across untrusted networks.

Set `DAOC_DB` in the `location = /` block. To include selected settings from `serverconfig.xml`, install `php8.3-xml`, uncomment `DAOC_CONFIG` and verify PHP-FPM can read the file. Restart PHP-FPM if you installed extensions while it was running.

```sh
sudo nginx -t && sudo systemctl reload nginx
```

Open [the VM dashboard](http://192.168.122.180:8080/) from the allowed host or use localhost with the default listener.

### Troubleshooting

| Symptom | Check |
|---|---|
| NGINX reload fails | Run `sudo nginx -t`. Check the opening brace in `location = / {`. |
| FastCGI socket missing | Run `ls -l /run/php/`. The Ubuntu PHP 8.3 socket is `/run/php/php8.3-fpm.sock`. |
| Primary script unknown | Verify `root /var/www/webui/public;` and run `sudo -u www-data test -r /var/www/webui/public/index.php && echo OK`. |
| Saved data unavailable | Run step 3 and check `sudo tail -30 /var/log/nginx/error.log`. An empty `DAoC dashboard:` message can mean a missing path or unreadable file. |
| CLI works but the page fails | Run `sudo nginx -T 2>&1 \| grep DAOC_DB` and verify the active server block. Check that PHP-FPM has SQLite3 enabled and can access the same path. |

## Optional database snapshot

To isolate PHP from the game directory, create a private snapshot directory readable by the PHP-FPM group. Run these commands as the game owner with the SQLite CLI installed.

```sh
sudo install -d -o riho -g www-data -m 2750 /srv/daoc/snapshots
(
    set -e
    umask 027
    cd /srv/daoc/snapshots
    sqlite3 /home/riho/daoc/server/data/opendaoc.sqlite3.db ".backup world.next.db"
    sqlite3 world.next.db 'PRAGMA journal_mode=DELETE'
    chmod 0640 world.next.db
    mv world.next.db world.db
)
```

Set `fastcgi_param DAOC_DB /srv/daoc/snapshots/world.db;` in NGINX, validate and reload. Repeat the backup to refresh the snapshot.

## What the pages show

- **Saved overview** shows saved population totals, bot objectives and the last server statistics sample, if recorded. A dead online bot counts as online. Totals include retired records.
- **Server rules** lists every ServerProperty row with saved value, default and description. Some properties require a restart or reload. Hard-coded gameplay logic and transient overrides are outside this view.
- **World state** shows stored relic and keep ownership. Region and relic IDs come from the world database.
- **Players** lists all saved player characters including offline characters. **Bots** lists persistent autonomous bots. Temporary companions have no saved roster. Search across columns with space-separated terms and click column headings to sort.
- Click a bot name to inspect its saved progress, equipment and bags. The inventory query uses `offlinebot:<BotId>` and resolves both unique and template items. Items listed on the Realm Exchange are excluded. Condition is the raw stored value.

Refresh to query again. Each page uses one SQLite read transaction. Saves can lag gameplay. The saved pages cannot confirm current player sessions or unsaved AI decisions.

Compare this dashboard’s `game.php` constants with these files in the separate game server checkout — `src/GameServer/gameobjects/GamePlayer.cs`, `src/GameServer/Enums/eCharacterClass.cs` and `src/GameServer/gameutils/IGameInventory.cs`. Bot realm levels follow `AutonomousBotRealmPointRewards.RealmLevelFor`.

## Optional bot history

After installing the dashboard, open **Bot diagnostics → View progression history**. The optional CLI collector samples saved bot counters every five minutes and keeps seven days in a separate SQLite file. The Live socket collector is independent. A Git pull alone does not install either service.

Check `collector/daoc-history.service` for the game user, PHP reader group, PHP executable and game database path on this host. Point the collector and dashboard at the same world. Install from the trusted checkout on the test VM first.

```sh
sudo install -d -m 0755 /usr/local/lib/daoc-webui
sudo install -m 0644 collector/history.php /usr/local/lib/daoc-webui/
sudo install -m 0644 collector/daoc-history.service collector/daoc-history.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now daoc-history.timer
sudo journalctl -u daoc-history.service -n 10 --no-pager
```

The service creates `/var/lib/daoc-history/bots.sqlite3` outside the web root. PHP-FPM needs read access only. If relocating, update the service output path, writable state directory and FastCGI `DAOC_HISTORY` together. After two successful collections, check the displayed sample times and compared count. Select a bot and open **View progression timeline** for its XP chart and per-sample changes. Disable with `sudo systemctl disable --now daoc-history.timer`. Stopping collection preserves history. Use a fresh history file if replacing the world or resetting bot IDs.

## Live game view

On the game host, use a trusted checkout outside the web root. The supplied installer targets the existing Ubuntu layout with game user `riho`, admin socket `/home/riho/daoc/server/run/admin.sock`, PHP-FPM group `www-data`, and NGINX root `/var/www/webui/public`. Adjust the unit and installer first for other paths. Install PHP CLI 8.1+ if missing.

```sh
sudo sh ./install-live.sh
sudo systemctl status daoc-webui.timer
```

This replaces the dashboard PHP, CSS and JavaScript files, installs a root-owned CLI helper outside the web root and activates a systemd timer. It leaves NGINX, the game files, and the game process alone. Open `/?page=live`. The home page defaults to Live once the snapshot exists. Use Saved overview for historical data.

The game owner's helper calls only `server.status`, `bots.list` with `onlineOnly`, and `rvr.status` every ten seconds. Keep the privileged admin socket private. PHP-FPM only reads the atomically replaced `/run/daoc-webui/state.json` (override with `DAOC_LIVE` in FastCGI). Restrict dashboard access to trusted admins. There is no built-in authentication.

The Live page refreshes every ten seconds. Counts and rosters are separate samples and can briefly differ. The game regenerates RvR reports approximately every 30 seconds. The dashboard hides snapshots older than 30 seconds and RvR reports older than 90 seconds. Server unreachable can also mean the socket is missing or inaccessible. For human players, the collector returns only an online count. Character rows, inventory and realm points come from saves.

For troubleshooting, check `sudo journalctl -u daoc-webui.service -n 20`, `sudo -u www-data test -r /run/daoc-webui/state.json`, and run `./daoc-admin status` as the game owner from the server directory. To stop polling, use `sudo systemctl disable --now daoc-webui.timer`.
