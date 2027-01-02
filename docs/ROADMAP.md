# Handoff for the next development session

## Starting point

The owner split the WebUI into its own Git repository to develop it independently from the Linux DAoC game server. This handoff describes web commit `e7368e1` and server commit `015b1ca`. Check the current revisions when revisiting a contract. The original population was 900 persistent bots created at level 1, 300 per realm. Treat this as a test scale, never a hard-coded count or a claim about today's population.

The owner wants to inspect the actual world, player and bot progression, gear and activity. Keep saved data and runtime observations distinguishable. Use the [source map](ARCHITECTURE.md) for the UI, [database guide](DATABASE.md) for saved fields and [protocol guide](ADMIN-PROTOCOL.md) for current reports. The [13-section bot analysis](BOT-SYSTEM-ANALYSIS.md) records server behavior at the pinned revision.

## Current evidence

- Implemented saved overview, settings, keeps and relics, searchable character and bot lists, and individual bot gear and backpack views. The owner confirmed database access on Ubuntu after the home-directory permission fix.
- Implemented the separate collector and auto-refreshing Live page. Earlier development exercised NGINX and PHP-FPM with synthetic data, including a simulated admin socket and 900 bots. Blackview has a Live service override. End-to-end Live results remain unconfirmed on both hosts.
- Bot diagnostics shows saved progress gaps, save age, deaths, recoveries and roster breakdowns. Run `php tests/diagnostics.php` for the synthetic 900-bot smoke test. Keep synthetic fixtures separate from real accounts and game saves. The owner reports that the game also runs on a separate external server that can pull committed WebUI changes. Use the private Ubuntu VM for testing. See the [deployment notes](DEPLOYMENT.md).

## Suggested next steps

These are proposals, not scheduled work.

1. Verify the collector on the test VM first. Compare Live counts and bot zones with the game owner's admin CLI at approximately the same time. Record observed freshness and any missing fields. Verify the external server separately when rolling out Live.
2. Extend smoke tests using disposable SQLite and JSON fixtures. Cover stale feeds, permission failures, masked secrets, realm rank boundaries, equipment and searches across 900 bots.
3. Confirm that Blackview’s history timestamps advance across two collections. Read-only file access was confirmed by the owner. Verify the [optional five-minute history collector](../README.md#optional-bot-history) on the VM. Compare saved progression deltas and monitor database size over seven days. Local coverage uses `php tests/history.php`.
4. Evaluate a performance page. SQLite already has historical server samples when enabled. Game-loop duration, AI timing, queue depth, database contention and pathfinding throughput require verified sources or additional server instrumentation. The current three collector operations do not supply them.

The current dashboard uses SQLite and has no built-in authentication or write-capable administration. The launcher is a separate project.
