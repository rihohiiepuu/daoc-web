# Dashboard architecture and local testing

The WebUI reads game saves, optional bot history and an independent Live feed. PHP can render the Live page even when SQLite is unavailable. The saved pages work without the collector.

```text
Game saves → SQLite → PHP-FPM saved pages
Game SQLite → history CLI → separate SQLite → PHP-FPM progression comparisons
Game process → owner-only Unix socket → systemd collector → state.json → PHP-FPM Live
Browser → NGINX → public/index.php → HTML
```

## Source map

| Location | Responsibility |
|---|---|
| `public/index.php` | Selects a page from a fixed list. Renders tables and facts, escapes values, opens one read transaction per saved page and handles errors. |
| `game.php` | Class, realm, slot and rank mappings, bot status and inventory resolution. |
| `diagnostics.php` | Summarizes saved non-retired bots and filters by progress gap at save time. |
| `live.php` | Reads the collector file, checks freshness, renders population, active bots, objectives and battleground reports. |
| `public/table.js` | Filters rendered rows by all search terms, sorts with a numeric collator and refreshes the Live section every ten seconds. |
| `public/style.css` | Responsive layout, scrollable tables, sticky headings and status colors. |
| `collector/` | Independent history and Live CLI collectors and systemd units. See [wire format](ADMIN-PROTOCOL.md). |
| `nginx.conf.example`, `install-live.sh` | Routing and host installation. See [deployment](DEPLOYMENT.md). |

The route is `/?page=live|overview|rules|world|players|bots|diagnostics`. With no recognized page, the presence of the collector file selects Live, even when stale. Otherwise the default is Saved overview. Bot lists and diagnostics link to `/?page=bots&id=123`, which always uses saved data. Invalid or missing bot records return HTTP 404. Saved data failures return HTTP 503. Live feed problems appear as page warnings.

NGINX allows the root, CSS and JS paths explicitly. When adding an asset, update NGINX and both install procedures. The current content security policy limits scripts and styles to the same origin. Keep behavior in external files.

## Local checks

Run from the web repository root. Node is only needed for the JS syntax check.

```sh
for f in game.php live.php diagnostics.php public/index.php collector/export.php collector/history.php tests/diagnostics.php tests/history.php; do php -l "$f" || exit 1; done
php tests/history.php # also runs tests/diagnostics.php
node --check public/table.js
sh -n install-live.sh
php -r 'require "game.php"; foreach ([0=>"RR1L0", 1=>"RR1L1", 25=>"RR1L2", 7125=>"RR2L0"] as $rp=>$expected) { if (rankLabel($rp) !== $expected) exit(1); }'
```

For a local preview using a disposable SQLite fixture, set `DAOC_DB` to its absolute path and `DAOC_LIVE` to a separate test JSON path. Use the [sample payload](ADMIN-PROTOCOL.md) with a current timestamp. The PHP development server does not test NGINX or FastCGI permissions.

```sh
DAOC_DB=/tmp/daoc-test/world.db DAOC_LIVE=/tmp/daoc-test/state.json php -S 127.0.0.1:8081 -t public
```

## Regression checklist

- Check all saved pages, empty tables, missing database, masked settings, and HTML escaping in bot names and activities.
- Exercise 900 bots across three realms. Check level and rank sorting, filtering, unknown bot IDs and inventory ownership. Compare the fixture before and after read-only requests.
- Check good, missing, stale and partial reports. Confirm refresh preserves search text, focus, sorting and scroll position. Confirm stale RvR data disappears.
- Test the deployment configuration separately with `nginx -t`. A successful syntax check does not establish that the game host can serve the page.
