# Runtime data and collector contract

The game exposes a local Unix socket with administrative privileges, including shutdown and deletion. Keep it private to the game owner. The web worker reads a file and has no reason to connect to the socket.

## Three operations

`collector/export.php` is a CLI script. It opens one connection and sends UTF-8 JSON, one request and response per line. The IDs are integers. The server uses camelCase. The collector issues these requests in order if status succeeds.

```jsonl
{"id":1,"op":"server.status"}
{"id":2,"op":"bots.list","args":{"onlineOnly":true}}
{"id":3,"op":"rvr.status"}
```

| Request | Interpretation |
|---|---|
| `server.status` | Server identity, version, edition and process uptime. Humans are authenticated clients in Playing state excluding bot dummy clients. Bot count comes from the registry. Population cap 0 means the whole roster. |
| `bots.list` | Active bots matched to saved IDs. The server prefers runtime level and zone, with record fallbacks. Activity and goal come from the bot record. Status and list are separate samples. |
| `rvr.status` | Reads the server's periodic `rvr-world.json` report. The initial report may be missing for about 30 seconds. Objectives carry owner, state, location and forces. Battleground counts distinguish inside from travelling. |

A success carries `id`, `ok: true` and `result`. A failure carries the same ID, `ok: false` and an error with code and message. The collector checks response IDs, allows roughly 16 MiB per line, uses a two-second connect timeout and three-second stream timeout, and retains earlier successful results on a later failure. Never build socket requests from browser parameters.

## Example collector file

This is synthetic data. Replace `at` with current Unix seconds and `updatedUtc` with the current UTC time for a fresh test. The browser receives rendered HTML.

```json
{
  "at": 1798761600,
  "status": {
    "name": "Fixture", "version": "1.0", "edition": "test", "uptimeSeconds": 120,
    "playersOnline": 2, "botsOnline": 1, "botRoster": 3,
    "populationEnabled": true, "maxActiveBots": 0
  },
  "bots": [
    {"id": 7, "name": "Example", "realm": "Albion", "class": "Scout", "race": "Briton",
     "level": 23, "zone": "Thidranki", "activity": "Moving", "goal": "Patrol",
     "online": true, "deleting": false}
  ],
  "rvr": {
    "updatedUtc": "2027-01-01T00:00:00Z",
    "objectives": [
      {"kind": "Keep", "name": "Example keep", "owner": "Albion", "state": "Held",
       "location": "Thidranki", "forces": "1"}
    ],
    "battlegrounds": [
      {"name": "Thidranki", "minLevel": 20, "maxLevel": 24, "centralKeep": "Example keep",
       "owner": "Albion", "albionInside": 1, "midgardInside": 0, "hiberniaInside": 0,
       "albionTravelling": 0, "midgardTravelling": 0, "hiberniaTravelling": 0}
    ]
  }
}
```

## Timing and failure states

The systemd timer and browser each run on their own ten-second cadence. The collector records the start time, writes a sibling `.next` file and renames it into place. A readable file can survive a stopped timer.

- Missing or undecodable snapshot, or no `at` field, means the feed is unavailable.
- A poll older than 30 seconds or over five seconds in the future triggers an updates-stopped warning.
- A fresh poll with null status means the helper ran but could not obtain server status. An empty bot list is valid. A null list signals missing data.
- A missing RvR timestamp or a clock difference greater than 90 seconds hides the RvR section's data.

## Server source references

Under `src/` in the game repository, see `Admin.Protocol/AdminProtocol.cs` for DTOs, `Admin.Host/AdminSocketHost.cs` for framing and permissions, `Admin.Host/AdminService.cs` for status, `Admin.Host/BotRosterAdmin.cs` for population and lists, `Admin.Host/OptionsAdmin.cs` for RvR conversion and `Bots/autonomous/AutonomousRvrDashboard.cs` for report creation.
