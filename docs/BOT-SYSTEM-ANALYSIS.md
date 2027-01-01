# Autonomous bot system analysis

Game server revision `015b1ca` · Read-only review of the implementation and bundled world settings

## What matters for this roster

The operator reports **900 persistent bots, 300 per realm, all created at level 1**. Creation level says nothing about today's levels. I did not inspect a live database, logs or running server. No server, tests or benchmarks were run for this review.

- **All 900 can be active** under the shipped population settings. They need no human online. Logging in and making progress are separate steps. A parked bot earns no background XP.
- **A flat XP bar has several explanations.** A bot can be traveling, training, resting, recovering, waiting for a party, fighting in RvR or already level 50. Check its current assignment, last outcome and inventory before treating it as stuck.
- **The default goal mix makes large automatic raids unlikely.** Even if all 300 in one realm reach 50, its group PvE target is about 120. Opening an automatic realm raid requires 200 eligible same-realm group PvE bots and a full party initiating it. This is a practical constraint, not a proof that a raid can never form.
- **Frontier duty starts earlier than organized sieges.** Ordinary frontier assignments start at 20. The main siege event path requires level 50. A battleground tour is a separate goal with zero default weight. PvE camp selection can still take bots into a battleground.
- **Two operational limits deserve attention.** I found no production call enforcing the advertised 4 ms decision budget. The regular persistence queue processes at most 16 bot snapshots per second. Dashboard or database lag alone cannot establish that the AI has stopped.

### How to read the evidence

Sections 1–13 describe code paths and shipped values. **Estimate** and **diagnostic hypothesis** identify deductions that require runtime evidence. A mechanic being implemented does not establish a successful dungeon clear, capture, or a particular leveling rate. References use repository-relative paths and one-based source lines at the revision above. For brevity, `A/` means `src/Bots/autonomous/`, `B/` means `src/Bots/`, `G/` means `src/GameServer/`, and `P/` means `world/patches/`. The property matrix in §12 distinguishes code fallbacks from shipped values. Timers, thresholds and odds described elsewhere are code constants unless a setting is named.

A persistent bot is a `GameNPC` implementing `IGamePlayer` and item ownership. Its brain issues server actions directly. No game client is needed. Temporary companions, human characters and persistent bots in player-led groups have different eligibility rules. The controller does not advance parked characters by elapsed time. Saved deadlines can still expire while the server is down.

**Evidence** — `B/GameBot.cs:32,2324–2422`, `A/AutonomousPopulationController.cs:17–26,109–132,184–231`, `A/AutonomousObjectiveAssignments.cs:77–88,212–242`, `B/BotGroupInvite.cs:5–45`.

## 1. Leveling, XP and hunting areas

**Gameplay.** A level-1 record starts with zero XP and copper. Fresh placement tries a validated start, with a capital fallback and full initial resources. The bot selects a camp, travels, pulls and fights live NPCs. `AwardBotOnNpcKill` uses NPC XP or calculated group XP, applies a level-based cap and damage share, then calculates bonuses. Missing contribution or a nonpositive award can give zero XP. The group bonus component is 12.5% of base per additional counted member. Camp age and depletion affect the camp component.

`GainExperience` scales base XP using `bot_xp_rate` (1×), also using `rvr_zones_xp_rate` for the RvR case. It handles zone and item bonuses separately. The player XP table sets level thresholds. Leveling grows stats, refreshes abilities and resources, and queues a save. At 50 the bot records activity but discards further XP. Pending specialization points require an eligible trainer in the same region within 350 units. Leveling does not immediately spend them.

**Hunting.** `SelectCamp` uses a shared live spawn catalog, authored and observed levels, reachable regions, group size, party levels, route exclusions, recent failures and difficulty after deaths. A missing initial catalog causes a retry. The ordinary selection delay is 30 seconds plus the object ID modulo 8,000 ms. `WorkCamp` and `FindCampTarget` still need a viable live target. Travel can use walking, stable routes and realm teleporters.

| Party size | Natural maximum target con |
|---|---|
| Solo | Yellow |
| 2–3 | Orange |
| 4–5 | Red |
| 6–8 | Purple |

Solo selection normally starts at green. At level 50 a solo camp needs at least three qualifying spawns and at least half the spawns qualifying, with a monster level floor of 38. The con policy sets a normal group minimum of yellow and allows recovery toward green. Shared groups apply a separate average-level window and reject grey targets for the highest member (§13). The table gives policy ceilings, not a guarantee of which enemies a party will engage. Grey targets are excluded from normal planning. When both environments are viable, dungeon preferences start at 10% solo, 30% grouped and 40% for level-50 groups, adjusted by availability. These are selection chances, not percentages of time. Solo Darkness Falls has a separate level-25 minimum and blue ceiling, subject to access and routes. A valid catalog entry alone does not ensure a successful pull or profitable camp.

**Evidence** — `src/Admin.Host/BotRosterAdmin.cs:110–153`, `A/AutonomousPopulationController.cs:184–231,269–323`, `G/serverrules/AbstractServerRules.cs:1762–1848` (`AwardBotOnNpcKill`), `B/GameBot.cs:486,1611–1695,3044–3104`, `A/AutonomousWorldBotController.cs:1190–1230,2532–2555,2706–2750,3039–3095,3176–3405,3467–3540,3741–3833,4013–4056`, `A/AutonomousBotDecisionEngine.cs:39–41,192–235,280–295` (`SelectPveEnvironment`), `A/AutonomousSoloCampFloor.cs:14–24`, `A/AutonomousDarknessFallsPolicy.cs:16–19,51–75`.

## 2. Loot, equipment and personal wealth

**Gameplay.** The server creates drops and determines ownership. `TryAutoPickUpMoney` credits the bot's own copper balance. `TryAutoPickUpItem` stacks or inserts into the backpack before removing the world item. It queues inventory persistence before appraising non-stackable loot. A full bag can block pickup. Raid loot uses a shared ledger favoring eligible nearby members who have received fewer items, with money divided among recipients. One drop is not copied to the whole raid.

Level-1 bots have starter weapon, ranged and instrument checks and earn armor. The admin's preset level-50 loadout is applied only at creation at level 50. Reaching 50 through XP does not run that admin path. Starter creation is an explicit equipment grant, unlike loot earned in combat.

**Upgrade and trade policy.** The ordinary score adds 10 × level, quality, 2 × DPS/AF and 3 × the sum of absolute bonus magnitudes, with validity checks and minimums. A suitable empty slot or an improvement **greater than 8** normally qualifies. Weapon, offhand and Savage-specific checks can change the decision. This heuristic does not optimize the whole suit against class stat caps. Bots can re-equip owned items, sell to merchants, buy useful items and trade through the Realm Exchange. The normal bot listing limit is one. Purchases spend real copper. There is no guaranteed wealth or upgrade rate.

**Task breaks.** At an eligible PvE boundary, the training roll is 90% if points are spendable. The unloading roll is 95% if at most six backpack slots are free. Town downtime has a separate 15% chance, lasting 15–30 minutes if the shared 30-minute service budget allows. These are conditional rolls. A merchant or trainer must still be reached. A blocked full bag can trigger disposal of expendable items at a merchant if no ordinary sale or listing is available. That cleanup is distinct from a paid sale.

**Evidence** — `G/serverrules/AbstractServerRules.cs:1084–1138,1665–1758` (`DropLoot`), `B/GameBot.cs:1508–1596,2395–2406,4309–4335`, `src/Admin.Host/BotRosterAdmin.cs:117–118,152–179`, `A/AutonomousBotEconomy.cs:22–23,71–120,198–288,383–435,542–583,602–688,730–805,864–880` (`EquipmentValue`, `TryGetEquipmentUpgrade`, `TrySpend`, `TryList`, `TryBuy`), `B/BotBrain.cs:1645–1755,1759–1864`, `A/RealmRaidLootOwner.cs:8–67`, `A/AutonomousObjectiveAssignments.cs:39–50,624–650`, `A/AutonomousBotDecisionEngine.cs:335–351`, `A/AutonomousWorldBotController.cs:581–601`.

## 3. Group formation and class composition

**Gameplay.** `PrepareCoordinatorTick` runs shared maintenance. `TryFormGroups` considers group PvE and RvR separately on 15-second schedules. The coordinator builds actual groups. For ordinary PvE formation, candidates share an objective, realm and region, must be within 30,000 units of the leader, and cannot be riding, returning from release, fighting, attacking or holding aggro. Below 50, levels must be within five of the leader. A 50 pairs only with other 50s.

- PvE tries **eight** first, with two tanks, two healers, one buffer and three attackers. Alternative templates allow seven, six or five. Continuing after losses has a separate check allowing 3–8 when the locked size matches and there is still a tank, healer and attacker.
- `BotPartyRoles.CanFill` allows hybrids. The healing list includes Cleric, Friar, Druid, Warden, Healer, Shaman and Paladin. Role eligibility is a class rule. It does not guarantee a particular spell is trained or usable.
- Leaders can plan a meeting near the camp. The party shares a target, a puller, readiness checks and a 45–120 minute task clock. A failed meeting or a missing role can delay pulls. A bot waiting for matchmaking can hunt outdoors and leaves a dungeon to do so. After 20 online minutes the allocator attempts a permitted alternative. A group-only configuration may leave it waiting.
- RvR grouping can start with two. The ordinary grouping policy retains a realm-local solo reserve of at least two or 35% rounded up for pools of four or more. Siege and raid assembly have separate rules.

**Raid consequence.** `AutonomousRealmRaid.TryJoin` requires an eligible full group of eight. A new automatic event also needs a successful 20% roll and at least 200 same-realm eligible group PvE bots at level 50. The roster ceiling is 300. Normal readiness requires 200 present after at least 15 minutes, dropping to 180 after 75 minutes for automatic events. The late exception cannot open an event with only 180 eligible bots. Forced events use separate recruitment. No successful raid is inferred from the presence of these rules.

**Evidence** — `A/AutonomousBotGroupCoordinator.cs:160–190,285–295,340–388,1035–1104,1475–1528,1554–1649,2710–2745,2826–2855`, `B/BotPartyRoles.cs:7–35`, `A/AutonomousGroupTaskClock.cs:15–35`, `A/AutonomousObjectiveAssignments.cs:295–320,445–474`, `A/AutonomousWorldBotController.cs:568–576,3371–3383`, `A/AutonomousRealmRaid.cs:155–164,272–300`, `A/RealmRaidRecruitmentPolicy.cs:5–40`.

## 4. Death, resurrection and recovery

**Gameplay and custom recovery.** `ProcessDeath` records the death location, cancels travel and charm work, retains the corpse and group, and starts a recovery timer. The brain can cast resurrection spells on group members and siege comrades. Selection and casting can fail. The server then uses bot-specific release logic.

- Ordinary release waits about 20 seconds without a viable resurrector or 90 seconds with one. A qualifying siege case can wait 240 seconds. The recovery callbacks can recheck at three-second intervals.
- A managed PvE group overrides those defaults. Nearby rescuers still fighting hold the corpse. Once combat clears, the group normally waits 60 seconds with resurrection available or 20 seconds without it. A cast in progress, the party's state and raid-specific handling can change the outcome.
- Release looks for an allowed bind, with special raid and siege locations and fallbacks. A successful move restores roughly one third of health, mana and endurance. A failed move keeps the recovery path alive. A returning member may need to travel back. The group resource readiness helper uses 90% health, 80% power if used and 80% endurance.
- Death retries can lower hunting difficulty and avoid recently failed targets. A chain of deaths and return trips can consume substantial time. I did not establish a player-identical XP death penalty from this path.

**Evidence** — `B/GameBot.cs:938–1040,1086–1159,1211–1309` (`HandleDeathRecovery`, `ReleaseToNearestBindAndReturn`, `OnResurrectedBy`, `ContinueReturnJourney`), `B/BotBrain.cs:5191–5285`, `A/AutonomousBotGroupCoordinator.cs:2500–2588` (`PveCorpseRecovery`), `A/AutonomousGroupRecoveryState.cs:58–60`, `A/AutonomousWorldBotController.cs:3741–3833`.

## 5. Persistence across restarts

**Stored state.** The persistent roster is `offline_world_bots`. `PrepareAutonomousStateSnapshot` updates the roster record with level, XP, RP, region, zone, coordinates, health, power, endurance, online/alive flags, trained specs, unspent specialization points, trainer progress and save timestamps. The record also carries copper, build plan, objective, deadlines and group metadata. Inventory uses a separate owner key `offlinebot:<BotId>`. The loading constructor restores the build, skills, items and bonuses and derives realm level from RP.

**Write and restart behavior.** `Queue` coalesces updates by bot ID. A one-second timer runs one batch of up to 16. Inventory and group updates have priority with room reserved for routine work. Status and inventory writes share a lock. A reported failure requeues the batch. Ordinary world removal also calls a direct save including inventory. Shutdown calls `FlushAll` for pending work, which logs and stops after three consecutive stalled attempts. Startup clears stale online flags, loads non-retired records and validates positions before admitting actors.

**Limits.** Real database persistence is asynchronous. A crash can lose pending changes. A shared lock does not prove atomicity across the two writes. **Estimate** — 900 distinct dirty bots at 16 per regular pass need at least 57 passes, absent direct saves or new work. This is a queue throughput example, not a save interval for every bot. The constructor clamps health to at least one and creates a fresh brain. Do not expect exact resumption of a corpse timer, cast, path, live party or siege from the saved metadata. UTC objective deadlines can expire across restarts. No elapsed-time XP or wealth grant was found.

**Evidence** — `B/GameBot.cs:2324–2422,2745–2776,3010–3042,3120–3168`, `A/AutonomousBotEconomy.cs:21–37,71–120`, `A/AutonomousBotGroupCoordinator.cs:2921–2964`, `A/AutonomousBotStatusPersistence.cs:21–60,83–114,124–205,244–301` (`SaveBatch`, `FlushAll`), `A/AutonomousPopulationController.cs:49–88,149–231,324–345`, `A/AutonomousObjectiveAssignments.cs:77–88,249–274`.

## 6. Autonomous RvR participation and eligibility

**Assignments.** `ReconcileIfDue` considers the live autonomous roster about once per minute, excluding helpers, player-led bots and bots occupied by between-task services. It shuffles candidates by realm and level band, honors ongoing assignments and group commitments, then fills deficits. These numbers illustrate the built-in goal weights for **300 eligible bots in one realm, all in the same band**.

| Level band | Solo PvE | Group PvE | Frontier RvR | Dedicated battlegrounds |
|---|---:|---:|---:|---:|
| 1–19 | 60% ≈ 180 | 40% ≈ 120 | 0 | 0 |
| 20–49 | 40% ≈ 120 | 40% ≈ 120 | 20% ≈ 60 | 0 |
| 50 | 20% ≈ 60 | 40% ≈ 120 | 40% ≈ 120 | 0 |

**Estimate.** If all 900 were still below 20 and eligible, the targets would be about 540 solo and 360 group PvE across the server. With mixed levels, the approximate per-realm frontier target is 0.20 × eligible levels 20–49 plus 0.40 × eligible level 50s. These are allocations, not counts at a frontier destination. A level-up need not immediately replace the current task.

**Gameplay.** Solo bots and warbands can travel, patrol, hunt and engage hostile players, bots and pets. `ExecuteRvr` is dispatched for ordinary RvR objectives independently of the level-50 event shortcut. The event planner routes sub-50 forces to reserve roaming or hunting. The threat scan respects hostility and attack eligibility. The ordinary roaming reserve and a separate deterministic 30% force-ID selection for reserve plans operate at different stages. Neither is a reliable percentage of bots physically engaged.

**Timing.** Ordinary timed assignments roll 45–120 minutes. An expired uncommitted solo RvR tour begins an intermission. Without a goals file the default path marks PvE completion required before another tour. With a saved configuration, eligibility checks the band's positive RvR weight instead. Even saving the same percentages can therefore affect reassignment. Group clocks and committed events can extend actual time away from PvE.

**Evidence** — `A/BotGoalSettings.cs:31–57`, `A/AutonomousBotGoalPolicy.cs:14–53`, `A/AutonomousObjectiveAssignments.cs:31–39,60–88,138–146,164–210,212–311,332–405,507–541`, `A/AutonomousBotGroupCoordinator.cs:285–295,1481–1500,1554–1568`, `A/AutonomousWorldBotController.cs:516–525,578–579,1749–1772,2234–2260,2345–2365`, `A/AutonomousWorldBotController.FrontierThreat.cs:26–58,75–113,126–165`, `A/AutonomousRvrEventLayer.cs:292–310,450–458` (`ChooseCore`, `ReservePlan`).

## 7. Battleground participation

| Battleground | Levels | Region |
|---|---:|---:|
| Abermenai | 15–19 | 253 |
| Thidranki | 20–24 | 252 |
| Murdaigean | 25–29 | 251 |
| Caledonia | 30–35 | 250 |

**Two routes in.** Dedicated tours default to 0% in each band. A positive `Battlegrounds` weight still needs a matching bracket. Excess slots return to PvE. Separately, `SelectCamp` can include a battleground for ordinary PvE when town teleporters are enabled and the bot or entire shared group fits. Seeing a bot in a battleground does not prove a dedicated RvR tour. Check `ObjectiveKind`.

**Gameplay.** The dedicated controller looks for realm teleporters, uses the portal arrival and exit routes, scans for threats and roams or attacks the central keep. Losing bracket eligibility or finding no reachable porter can end the tour. The wave counts living same-realm bots in the region regardless of goal. Fewer than eight inside leads to roaming on the assault path. A wave normally needs the greater of eight or 60% rounded down. After four minutes eight gathered can suffice. A spent wave can reform. Gates, staging feasibility and combat state affect the path. Assignment counts alone do not ensure a capture.

**Evidence** — `G/world/BattlegroundBrackets.cs:15–22,62–72`, `A/AutonomousObjectiveAssignments.cs:171–192,432–444`, `A/AutonomousBotGoalPolicy.cs:43–53`, `A/AutonomousWorldBotController.cs:603–604,3205–3214`, `A/AutonomousWorldBotController.Battleground.cs:26–105,191–225,275–305` (`ExecuteBattleground`, `TravelToBattleground`), `A/AutonomousBattlegroundWave.cs:21–25,43–78,95–116` (`WaveSize`, `ShouldGather`).

## 8. Keep capture, defense and siege warfare

**Event gates.** `ChooseRvrDestination` constructs a force. Its preliminary supply check mentions average level 35, but `ChooseCore` checks both average and minimum member level against 50. A new ordinary offensive siege needs at least four members and supply capability. A relic assault needs at least six. A carried ram or reachable and affordable ram kit plus backpack space matters. These are initiating-force requirements. The larger numbers below govern the shared assault.

| Default scheduled event | Attacker cap | Normal start | Reduced start | Defender cap | Third-realm cap |
|---|---:|---:|---:|---:|---:|
| Ordinary keep | 128 | 108 | 64 | 64 | 64 |
| Relic keep | 240 | 204 | 120 | 120 | 120 |

`Ready` uses counted attacker attendance and integer 85% or half-cap thresholds when scheduling is enabled. The separate legacy `SiegeReady` thresholds do not describe that default branch. The defender ratio defaults to 0.5 and is clamped to 0.25–2.0. Default home muster windows start at 12 and 25 minutes respectively, with extensions. New siege rolls are server-wide once per minute. With none active the probability starts at 25% and rises with idle time. With one or two active it falls to 4% or 1.2%. Eligibility and available targets still apply.

**Defense and capture.** `ObserveKeepAttack` and `PulseDefense` process actual attack alarms. The response pool includes active, alive level-50 autonomous RvR bots outside player-led parties. Siege parties can assemble from solo responders. Eligible operators take time-limited jobs for rams, trebuchets, catapults or ballistas. They use supply items, merchant purchases, ammunition where required, positioning, engine control and repairs. Limited money, stock, bag space, suitable classes, ground, range and enemy pressure can all interrupt a job.

The attack path checks doors before targeting the lord. Lord death calls the server rules. `NormalServerRules.ResetKeep` changes ownership using the killer's realm. This is actual combat and keep state, with custom bot scheduling and supply catalog support. Merely choosing an assault does not flip a keep.

**Estimate for 300 per realm.** Even an all-50 realm targeting 120 RvR assignments would need 108 of those 120 present for a normal keep start. A normal relic start requires 204. Its reduced threshold equals the entire nominal 120. Reserves, ongoing fights, travel and casualties make those attendance counts demanding. These targets can fluctuate and do not establish that an event failed.

**Evidence** — `A/AutonomousWorldBotController.cs:1987–2030,2345–2365`, `A/AutonomousRvrEventLayer.cs:19–37,234–260,292–310,385–411,481–486,561–571,635–641`, `A/RealmEventPolicy.cs:42–62`, `A/AutonomousRvrEventLayer.Defense.cs:45–75,189–210,254–270`, `A/AutonomousBotGroupCoordinator.SiegeParties.cs:14–48`, `A/AutonomousSiegeJobs.cs:14–65`, `A/AutonomousWorldBotController.Siege.cs:60–102,142–260,414–482` (`CanSupplySiege`, `TryRunSiegeJob`, `SupplySiegeItem`), `B/BotSiegeRuntime.cs:29–104,113–140`, `G/keeps/Gameobjects/Guards/Lord.cs:159–221,268–306`, `G/serverrules/NormalServerRules.cs:356–360`.

## 9. Realm rank and realm abilities

**Gameplay with bot-specific rewards.** The server handles eligible bot deaths through `Award` and player deaths through `PayGamebotsForPlayerKill`. Pet ownership is resolved. Nearby active hostile bot contributors can receive RP. The calculation considers victim value, participant count, an awarder-relative cap, damage fraction, relative realm level and a group contribution bonus. Bot victim deaths reset a repeat-kill window of 300 seconds by default, including deaths that pay nothing. A bot being in the area alone does not guarantee RP.

`GainRealmPoints` adds the award and derives realm level from the player threshold table. The direct bot method does not itself multiply by the normal player `rp_rate`. Do not assume changing that property scales this whole path. Realm progression can continue at character level 50.

**Spending.** The budget follows realm level, with a minimum of one point above character level 19. Fixed melee, caster, healer and archer plans check class availability, prerequisites, costs and maxima. Three newly available points and an affordable purchase can justify a trainer trip. Smaller purchases can occur during another training visit. The bot saves the trained budget and rebuilds abilities on load. The active-use policy covers Purge, Ignore Pain, Second Wind and First Aid, including class variants. For example, Ignore Pain requires combat, health below 30% and no stun or mez. This is a limited automatic build and trigger system.

**Evidence** — `G/serverrules/AbstractServerRules.cs:1034–1044,1916`, `A/AutonomousBotRealmPointRewards.cs:21–54,76–118,185–240`, `B/GameBot.cs:1599–1609,2407–2410,3044–3059,3159–3161`, `A/AutonomousBotRealmAbilities.cs:26–55,81–147,168–191,201–245,253–298` (`Plan`, `Points`, `WorthTrainerTrip`, `Train`, `Restore`, `UseActives`), `B/BotBrain.cs:1229`.

## 10. Population management and active limits

**Live actors.** Admin creation enables the population. `OnServerStarted` schedules the first poll after 500 ms, then every second. `RefreshControlPlane` reads `ServerProperty` and the non-retired roster. The normal refresh is eight seconds during admission and 30 seconds when satisfied, with a ten-second initial interval and an explicit refresh path. `DesiredActiveCount` uses roster size and the optional ramp, then `Poll` applies a positive maximum and subtracts active and pending actors. A missing or false population switch parks bots.

`SelectNext` favors the available realm with the fewest active plus pending bots, then realm ID and lowest bot ID. Slots are global. A limit does not promise exactly one third for every realm or rotate parked characters. Excess logouts prefer noncombatants, skip groups containing real players and queue at most 16 per pass. The population may temporarily exceed a reduced cap. Explicit admin deletion is a separate retirement and cleanup path.

**Estimate.** With 900 initially offline, enabled, no ramp, no cap and eight admissions per second, the minimum is 113 nonempty polls, roughly 1 minute 53 seconds. This is enqueue arithmetic. Slow polls, loading failures and game-loop work can extend it. A positive ramp aims for the first 33% over up to five minutes and spreads the remainder over the remaining window. Eight logins per second still limits admission. Neither the seeded `active_target=6000` nor the legacy `hard_active_cap` creates extra bots or limits this calculation.

**Evidence** — `src/Admin.Host/BotRosterAdmin.cs:65–99,182–217,248–274`, `A/AutonomousPopulationController.cs:25–26,49–73,91–172,184–242,324–390,522–562`, `A/AutonomousPopulationRamp.cs:13–39`, `A/AutonomousRealmLoginBalancer.cs:12–30`, `A/AutonomousPopulationProperties.cs:11–42`.

## 11. Performance and AI update frequency

**Scheduling.** `NpcService.Tick` prepares shared population, RvR, coordination and camp work before individual brains. `TickInternal` checks `NextThinkTick`, calls `Think` and schedules the next turn. `CurrentThinkMode` prioritizes combat, player-led behavior, rest, travel and planning in that order. `CurrentFidelity` caches visibility for about 5–6.5 seconds. An invisible actor uses efficient mode. Visible actors check for players within 6,000 units. The runtime branch matters more than the standalone fidelity selection helper.

**Calculated nominal intervals at exactly 900 active bots**, in milliseconds before noncombat staggering. These are policy outputs, not measured latencies.

| Mode | Nearby human | Standard | Efficient |
|---|---:|---:|---:|
| Combat | 250 | 350 | 500 |
| Travel | 1,260 | 2,016 | 3,276 |
| Resting | 2,160 | 3,456 | 5,616 |
| Planning | 3,250 | 5,200 | 8,450 |

Population pressure is clamped between 300 and 1,500 active bots. At 900 it is 0.5. Travel, resting and planning multipliers are 1.4, 1.2 and 1.3 after fidelity scaling. Noncombat turns add a stable bot-ID offset of less than one eighth of the interval. Special branches can override timing. An efficient planner taking several seconds between decisions can be healthy. World movement and combat are still live.

**Shared work and limits.** The registry samples population once per second and reuses snapshots for up to 250 ms. Group maintenance sweeps broken sessions at 500 ms intervals. Camp planning sends copied spawn data to a background worker, keeps native mesh checks in the game loop and retains the previous catalog on a planning error. Slow turns feed stall diagnostics. I found `ai_budget_ms=4` declared and a tested `MaximumDecisionsThisTick` helper, but no production caller of that helper or reader enforcing the field as a global budget. A 4 ms ceiling or a sustainable maximum population cannot be inferred. No CPU, memory, pathfinding or database timing was measured here.

**Evidence** — `G/ECS-Services/NpcService.cs:25–85`, `B/BotBrain.cs:1226–1258,1329–1338,2616–2639`, `A/AutonomousAiBudget.cs:20–47`, `A/AutonomousFidelityPolicy.cs:27–78`, `A/AutonomousBotRegistry.cs:14–38,63–87`, `A/AutonomousBotGroupCoordinator.cs:160–190,3023`, `A/AutonomousCampPlanningPipeline.cs:10–65`, `A/AutonomousPopulationProperties.cs:38–39`, `src/Tests/UnitTests/UT_AutonomousAiBudget.cs:25–32` (source inspected only).

## 12. Configuration reference

These are settings relevant to the reviewed paths, not an export of the operator's installation. An existing database can differ from a fresh build. The source of a default matters. For example, `P/200-offline_population_settings.sql:2–15` contains historical values. The controller reads the `ServerProperty` table directly via `ReadProperty`. The later patch `P/300-bot-login-speed.sql:1–3` updates the seeded ramp from 15 to zero.

### Population and diagnostics

| Property | Shipped or fallback value | Effect and source |
|---|---|---|
| `population_enabled` | true in shipped data, false fallback | Master switch. Admin creation also sets true. `P/200-serverproperty.sql:435`, `src/Admin.Host/BotRosterAdmin.cs:97–98` |
| `max_active_bots` | 0 | Whole roster, positive value caps concurrent bots. `A/AutonomousPopulationController.cs:109–115,339` |
| `bot_logins_per_second` | 8 | Clamped to 1–16 by the controller. `A/AutonomousPopulationController.cs:26,338` |
| `startup_ramp_minutes` | 0 after patch | No additional ramp. `P/200-serverproperty.sql:454`, `P/300-bot-login-speed.sql:3` |
| `active_target`, `hard_active_cap`, `initial_cohort_size` | 6000, 0, 3 in seed | Legacy or advisory fields. Code fallback for active target is 0. `P/200-serverproperty.sql:436–438`, `A/AutonomousPopulationProperties.cs:14–24` |
| `active_only`, `world_actor_only`, `allow_character_deletion` | true, true, false | Declared flags. No alternative offline simulator or deletion authorization check using these fields was found in the reviewed paths. Explicit admin deletion exists. `A/AutonomousPopulationProperties.cs:26–42`, `P/200-serverproperty.sql:439,455–457`, `src/Admin.Host/BotRosterAdmin.cs:182–217` |
| `ai_budget_ms` | 4.0 | Declared target, enforcement unconfirmed. See §11. `P/200-serverproperty.sql:456` |
| `bot_goal_attempt_tracking`, `bot_equipment_upgrade_tracking`, `bot_training_tracking` | true each | Diagnostic output. `A/AutonomousGoalDiagnostics.cs:9–18`, `P/200-serverproperty.sql:458–460` |

### Progression, travel and events

| Property | Shipped value | Interpretation and source |
|---|---|---|
| `bot_xp_rate`, `rvr_zones_xp_rate` | 1, 1 | Bot base and applicable RvR scaling. `P/200-serverproperty.sql:428,461`, `B/GameBot.cs:1689–1695` |
| `XP_Cap_Percent`, `max_camp_bonus`, `max_dungeon_camp_bonus` | 125, 0.55, 0.66 | Base cap percentage and camp fractions. `P/200-serverproperty.sql:111,293–294` |
| `xp_rate`, `rp_rate`, `money_drop` | 1 each | General rates. Do not double-apply them when estimating bot awards. `P/200-serverproperty.sql:426,429,431` |
| `group_max_member`, `rp_worth_seconds` | 8, 300 | General group size and repeat-death window. Bot party templates have separate hardcoded sizes. `P/200-serverproperty.sql:75,125` |
| `bot_route_threat_awareness`, `bot_use_town_teleporters` | true each | Route threat checks and free realm teleporters. The older `bot_town_teleporters=false` key is obsolete. `OFFLINE_DAOC_BOT_TELEPORTERS=1` also enables teleporters. `P/200-serverproperty.sql:464,469–470`, `A/AutonomousRouteThreatPolicy.cs:22–24`, `A/AutonomousTownTeleporters.cs:19–36` |
| `rvr_siege_staged_assault`, `rvr_siege_defense_ratio` | true, 0.5 | Staging and defender share. Admin input permits 0–1, while the policy clamps to 0.25–2. A value of zero does not eliminate defenders. `P/200-serverproperty.sql:467,471`, `src/Admin.Host/OptionsAdmin.cs:184–190`, `A/RealmEventPolicy.cs:45–51` |
| `neutral_raid_encounter_level_cap` | 0 | No cap from this setting. The older `neutral_raid_encounter_level=60` is superseded. This setting does not establish support for all raid encounters. `P/200-serverproperty.sql:466,468`, `A/RealmRaidNeutralEvents.cs:24–36` |
| `player_keep_defense_horn_sound` | 219 | Client alert, zero disables the sound. `A/AutonomousRvrEventLayer.Defense.cs:42–47` |
| `rvr_battleground_announcements`, `pve_realm_event_announcements` | true each | Separate announcement switches. `A/GameWideAnnouncements.cs:20–34`, `P/200-serverproperty.sql:473–475` |

**Goal configuration.** The server loads version 1 of `bot-goals.json` from its server root (normally `bin/`). An existing path in `OFFLINE_DAOC_BOT_GOALS` overrides it. Missing file uses §6 defaults. Rows `Levels1To19`, `Levels20To49` and `Level50` each contain `SoloPve`, `GroupPve`, `RvR` and optionally `Battlegrounds` (default 0). Values must be 0–100 and sum to 100. The first row forbids frontier RvR and the last forbids battlegrounds. Invalid files raise errors. Direct file edits are not polled. Admin `SetGoals` validates, saves and applies new settings for future choices. Login reconciles saved assignments. Admin options expose a subset of properties. The companion-only Bring a Friend option does not apply to persistent bots.

**Evidence** — `G/GameServer.cs:290`, `A/BotGoalSettings.cs:8–19,31–83`, `A/AutonomousBotGoalPolicy.cs:9–65`, `B/GameBot.cs:2328–2332`, `src/Admin.Host/OptionsAdmin.cs:22–51,129–152`, `B/CompanionBringAFriend.cs:5–31`, `A/AutonomousPopulationController.cs:324–345,555–562`.

## 13. Why one bot can appear stuck or stop leveling

The following are **diagnostic hypotheses**, not findings about any particular bot on this server. Compare two or more observations for the same bot ID. First establish whether it is active and below 50. Then distinguish lack of XP from lack of activity.

| Observation | What to check | Source |
|---|---|---|
| Listed but absent from the world | Population switch, cap, pending logins, retirement, failed placement or transfer. An existing record alone earns nothing. | `A/AutonomousPopulationController.cs:109–145,184–242`, `B/GameBot.cs:2712–2719` |
| No XP change but position or objective changes | Frontier tour, battleground, town break, trainer visit, service travel, player-led group or level cap. Compare XP directly. The XP progress log only reports first gain or a level change. | `B/GameBot.cs:1611–1625,1678–1686`, `A/AutonomousWorldBotController.cs:568–605` |
| Repeated camp selection or no suitable target | Initial catalog unavailable, empty spawns, failed route, quarantine, con filters, inaccessible dungeon or unreachable target. Shared groups also select the highest available level between average +3 and average + a bonus clamped to 3–10. An empty range returns zero. | `A/AutonomousWorldBotController.cs:2532–2555,3176–3245,3333–3385`, `A/AutonomousGroupTargetPolicy.cs:45–55` |
| Kills but little or no XP | Check actual damage contribution, party credit, cap, camp depletion and rate. Raid activity credit can be recorded separately from an XP award. | `G/serverrules/AbstractServerRules.cs:1084–1098,1762–1848` |
| Group never pulls or keeps reforming | Missing class roles, leader-level gap, distance, different regions, regrouping, a member returning from death or insufficient resources. Check the 20-minute matchmaking and leader staging clocks separately. | `A/AutonomousBotGroupCoordinator.cs:27–34,1032–1104,1584–1596,2736–2743`, `A/AutonomousObjectiveAssignments.cs:445–461` |
| Repeated deaths or long corpse waits | Nearby combat can restart the resurrection wait. Check viable healers, bind location, return travel, gear and pending training. | `A/AutonomousBotGroupCoordinator.cs:2502–2558`, `B/GameBot.cs:979–1037,1086–1128` |
| Poor equipment or no new loot | Full bag, rejected insertion, no qualifying upgrade, insufficient money, occupied listing slot or failed service travel. Selling waits for a service phase. | `B/GameBot.cs:1523–1596`, `B/BotBrain.cs:1645–1658,1759–1816`, `A/AutonomousBotEconomy.cs:216–242,792–800` |
| Many actors seem stale together | Compare live activity with persisted timestamps, queue backlog, planning errors and slow-turn logs. A lagging database view and a stalled game loop require different evidence. | `A/AutonomousBotStatusPersistence.cs:244–270`, `A/AutonomousCampPlanningPipeline.cs:38–61`, `G/ECS-Services/NpcService.cs:52–85` |

**Implemented recovery.** `Observe` tracks movement and goal outcomes separately. Nominal thresholds are 15 minutes without meaningful movement and 45 minutes without goal progress. The movement threshold uses 96 units. Combat, XP, RP, loot, inventory, money, training, services and siege activity can count as progress. These checks are broader than leveling. Human-led parties, protected travel, coordinated holds, rallying and intentional town idle have exceptions. RvR is excluded from the goal timeout. Matchmaking bots hunting outdoors still receive ordinary monitoring.

The watchdog can repair an invalid location, attempt local recovery or move a bot to a safe capital, increment its recovery count and select a fresh goal or preserve an expedition. This relocation bypasses ordinary travel. A bot that continues fighting or moving without gaining useful XP may never meet a timeout. Conversely, seeing a capital relocation is evidence of recovery, not proof of the original cause.

**Read-only evidence to correlate.** The Bots view exposes activity, goal, target, destination, objective phase and expiry. The RvR snapshot separates bots inside a battleground from those traveling. Compare those with level, XP, RP, copper, death and recovery counts, last meaningful progress and last save when available. Search existing logs by bot ID and time for `AUTONOMOUS_GOAL_ATTEMPT`, `AUTONOMOUS_XP_PROGRESS`, `AUTONOMOUS_LOOT_REJECTED`, `AUTONOMOUS_EQUIPMENT_UPGRADE`, `AUTONOMOUS_TRAINING`, `BOT_REALM_ABILITY_TRAINED`, `RVR_SIEGE`, `BG_WAVE_ASSAULT` and `AUTONOMOUS_STATUS_PERSISTENCE`. An absent event line can reflect filtering, settings or a task still in progress.

**Evidence** — `B/BotBrain.cs:1226–1229`, `A/AutonomousStuckWatchdog.cs:37–42,106–125,160–192,275–321,351–418,477–523,551–554`, `A/AutonomousBotDashboard.cs:51–65`, `src/Admin.Host/OptionsAdmin.cs:155–172`, `A/AutonomousGoalDiagnostics.cs:60–67,196–206`, `A/AutonomousBotEconomy.cs:312–320`, `B/GameBot.cs:1588,1684,3100`, `A/AutonomousBotRealmAbilities.cs:241`, `A/AutonomousWorldBotController.Siege.cs:512`, `A/AutonomousBattlegroundWave.cs:107–115`, `A/AutonomousBotStatusPersistence.cs:267`.
