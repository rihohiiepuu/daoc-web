# SQLite reference for dashboard queries

The server owns the schema. This reference covers the columns consumed by the dashboard against game revision `015b1ca`. No schema import or migration runs in PHP.

## Reading the world database

`public/index.php` reads `DAOC_DB` from FastCGI. It checks for a readable regular file, opens with `SQLITE3_OPEN_READONLY`, enables exceptions, sets a 1,500 ms busy timeout and uses `trusted_schema=OFF` and `query_only=ON`. Each saved page reads one transaction. When WAL is active, PHP may need read access to adjacent shared-memory and WAL files. See [deployment](DEPLOYMENT.md).

| Source | Fields used and meaning |
|---|---|
| `DOLCharacters` | `Name, Realm, Class, Level, RealmLevel, RealmPoints, Region, LastPlayed`. A row represents a saved character. One human can own several. Last played does not establish a current session. |
| `offline_world_bots` | `BotId` joins saved and active bots. `Name, Realm, ClassName, Level, RealmPoints, ZoneName, Activity` feed the roster. `IsRetired, IsOnline, IsAlive` give saved status. |
| Bot detail and overview | Same bot table adds `Experience, MoneyCopper, DeathCount, CurrentGoal, LastUpdateUtc, ObjectiveKind`. The overview shows the latest update across the roster. Check individual timestamps before diagnosing delays. |
| `ServerProperty` | `Category, Key, Value, DefaultValue, Description`. Mask both value columns for sensitive keys. The saved setting can differ from a loaded runtime value. Optional XML settings use a separate allowlist in `serverConfig()`. |
| `serverstats` | Latest `StatDate`, client count, CPU, managed memory in KiB and per-realm counts. The page converts memory to MiB. An empty table is valid. |
| `Keep` | `KeepID, Name, Region, OriginalRealm, Realm, Level, ClaimedGuildName`. Realm denotes the saved owner. |
| `Relic` | `RelicID, Region, OriginalRealm, Realm, LastCaptureDate`. Live objectives have a separate report timestamp. |

## Roster semantics

Realm codes are 0 neutral, 1 Albion, 2 Midgard and 3 Hibernia. Companions are temporary and do not have persistent roster rows. Status precedence is retired, offline, dead, online. Saved totals include retired bots. An online dead bot contributes to the saved online count. The live roster size excludes retired bots.

`game.php::rankLabel` uses the player's stored realm level when nonzero. Bots derive it from their realm points using the highest matching threshold. Zero points give RR1L0. Raw level 43 gives RR5L3. Look up thresholds in `src/GameServer/gameobjects/GamePlayer.cs` and `RealmLevelFor` in `src/Bots/autonomous/AutonomousBotRealmPointRewards.cs`. Player class IDs come from `src/GameServer/Enums/eCharacterClass.cs`.

## Bot diagnostics

`/?page=diagnostics` groups non-retired records by realm and class, zone and activity. DeathCount and RecoveryCount are saved totals. For bots marked online and alive, the gap is the whole minutes between LastMeaningfulProgressUtc and LastSavedUtc. Save age uses dashboard UTC time. Missing or invalid UTC timestamps, future saves and progress later than the save yield unknown gaps. The optional `minutes` threshold defaults to 45 and accepts 1–10080. With `gaps=1` only the roster table is filtered.

See `src/Bots/GameBot.cs` and `src/Bots/autonomous/AutonomousStuckWatchdog.cs`. Movement, rewards and recovery can refresh progress. The gap may include earlier downtime or intentional waits. The threshold is a dashboard filter independent of the server's movement and goal clocks.

## Progression history

Only `collector/history.php` writes the [optional history file](../README.md#optional-bot-history). It opens the game read-only and records non-retired bots. A successful transaction adds a sample (Unix seconds), inserts stats keyed by sample and BotId, and removes samples older than seven days with cascading deletes. At 900 bots and five-minute intervals this is about 1.8 million rows. SQLite reuses freed pages. Monitor disk use on the host.

`/?page=diagnostics&hours=24` compares the latest sample with the earliest one inside the selected window (1, 6, 24 or 168 hours ending at that sample). The page shows signed differences in Level, Experience, RealmPoints, DeathCount and RecoveryCount, plus both LastSavedUtc values. BotId must match both samples and the current non-retired roster. The history file stores no names. Negative changes may reflect losses or resets. Collection times describe database reads, and intermediate gaps or repeated saves can conceal activity. The collection panel shows the latest snapshot time and roster size, total retained samples and the interval between the two newest samples across all bots and windows. It reads stored samples and cannot establish whether the timer is running. Intervals over ten minutes and empty rosters trigger warnings. Samples older than 15 minutes or more than five seconds ahead trigger a warning.

From bot details, open **View progression timeline** (`/?page=diagnostics&hours=24&id=123`). The timeline reads one bot by bound ID, including any samples before retirement. The XP chart runs oldest to newest. The table shows newest first, with signed changes from the preceding available sample. Intervals over ten minutes break the chart line and are marked in the table. The precise event time within a sampling interval is unknown.

## Inventory join

1. Validate a positive integer bot ID and bind it to the saved bot query. Bind the text `offlinebot:<BotId>` to `Inventory.OwnerID`. Names can change.
2. Keep `OwnerLot = 0` for personal items. Realm Exchange listings use other lots.
3. Left join `Inventory.UTemplate_Id` to `ItemUnique.Id_nb` and `Inventory.ITemplate_Id` to `ItemTemplate.Id_nb`. Prefer unique name, level and quality. Keep unresolved rows and fall back to identifiers for display.
4. Use `SlotPosition` and the explicit `SLOTS` map for equipment. Backpack slots 40–79 display as 1–40. Other slots go to other storage. Section counts are occupied rows. `Count` is stack size and `Condition` is a raw value.

Verify slot changes in `src/GameServer/gameutils/IGameInventory.cs` and the owner prefix and record definition in `src/Bots/autonomous/AutonomousBotEconomy.cs`. The regular queue in `AutonomousBotStatusPersistence.cs` processes up to 16 snapshots per second. Direct saves and coalescing affect timing. A delayed save is insufficient evidence of an AI stall. See [bot analysis, sections 5 and 13](BOT-SYSTEM-ANALYSIS.md).
