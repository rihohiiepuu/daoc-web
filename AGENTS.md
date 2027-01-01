# Working on daoc-web

This is the standalone, read-only admin dashboard for an Offline DAoC game server. Start a new session here and read [the current handoff](docs/ROADMAP.md). Check the working tree before editing. The owner prefers concise updates, practical fixes and clear distinctions between verified behavior and assumptions.

## Where to look

| Task | Reference |
|---|---|
| Understand the pages, edit PHP or JS, run local checks | [Architecture and testing](docs/ARCHITECTURE.md) |
| Query characters, bots, inventory, settings or world ownership | [Database reference](docs/DATABASE.md) |
| Update the live feed or diagnose stale reports | [Admin protocol](docs/ADMIN-PROTOCOL.md) |
| Install or troubleshoot NGINX, PHP-FPM, ACLs and systemd | [Setup](README.md) and [deployment notes](docs/DEPLOYMENT.md) |
| Interpret AI, progression, saves, RvR or server defaults | [Bot system analysis](docs/BOT-SYSTEM-ANALYSIS.md), by section |

The development checkout is `/data/github/offline-daoc/daoc-web`. The independent server checkout is `/data/github/daoc-linux-server-bots`. Paths beginning with `src/` in these docs refer to that server repository. The web app runs without the server source tree. If it is unavailable in a new workspace, use the references here and flag anything that needs rechecking against a newer server revision.

## Development boundaries

- Keep WebUI work here. Inspect the server source for semantics. Read its own AGENTS.md before any requested server work. Do not start or deploy the game server without the owner's approval.
- Maintain PHP 8.1+ compatibility, plain JS and CSS. Ubuntu uses PHP 8.3. Keep the interface simple and usable with 900+ bots. Keep only the public entry point and static assets under `public/`.
- Use read-only SQLite access and bound parameters for dynamic values. Keep XML field selection explicit and escape all rendered game data with `h()`. Keep passwords, tokens, private settings and account details out of output, logs and fixtures.
- Only the CLI collector may read the privileged admin socket. Keep the web process unprivileged. Never pass browser-supplied operations to the socket. Keep databases, generated reports, real player data and machine credentials out of Git.
- Separate saved state from sampled runtime data. Distinguish human characters, temporary companions and persistent autonomous bots. Preserve timestamps and failure states. A stale record cannot prove a bot is stuck.
- Test against synthetic data. Report separately what was linted, tested locally and observed on the game host. Update the relevant reference when a query, protocol, deployment path or feature changes.
