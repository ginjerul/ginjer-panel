# Ginjer Panel

Tools for running a sharded [Nodes](https://github.com/ginjerul/ginjer-nodes) Minecraft network on [Pelican Panel](https://pelican.dev): a Velocity proxy in front, several [Reef](https://github.com/ginjerul/reef) shards that split one world between them, and a Redis that Nodes uses to keep the shards in sync.

This is not a fork of the panel. It's a Pelican **plugin** plus **eggs**, so you run normal Pelican and keep getting its updates and security fixes.

| Folder | What it is |
|---|---|
| `plugins/ginjer-network/` | The **Ginjer Network** plugin for the admin area |
| `eggs/egg-reef-shard.yaml` | Egg for one Reef shard with Nodes and GinjerMap |

## Ginjer Network plugin

Under **Ginjer → Networks** in the admin area, a network groups the servers that belong together:

- **Servers:** add the Velocity proxy, every Reef shard (each with its shard name, as in `velocity.toml`) and Redis. Mark one shard as the **Nodes leader**.
- **Power:** start, stop, restart or kill the whole network in the right order. Start goes Redis, then the leader, then the other shards, then the proxy. Stop goes the other way round, so players leave first and the leader saves last.
- **Push config to shards:** writes the `sharding` section of `reef.yml` (the same regions everywhere, each shard's own `this-server`) and of `plugins/nodes/config.yml` (leader or follower, shard name, Redis) on every shard. Nodes' config keeps all its comments. Before pushing, it checks that the regions are valid, that every shard owns an area and that there's exactly one leader.
- **Status:** for each shard, its state, Nodes role, TPS and time per tick, players, memory and CPU. It also shows the shard that holds the Nodes leader lock in Redis, and warns when that isn't the leader set in the panel (after a failover). TPS and tick time need a Nodes version that reports them.
- **Health checks:** every minute, root admins get a notification when a shard goes down, stops syncing with Nodes, or stays below a TPS threshold for a few minutes, plus one when it recovers. A lagging shard can optionally be restarted. Planned restarts (updates, backups) don't raise alarms. Set it up under **Health checks** on the network.
- **Update shards:** downloads the newest Reef (Reef's `dev-main` release by default), Nodes and GinjerMap (a release of your Nodes repository; a private one needs a GitHub token, stored encrypted) once. It uploads them to every shard, then restarts the shards one at a time, followers first and the leader last, waiting for each to come back. Every upload finishes before anything restarts, and a shard that doesn't come back stops the rollout. **Power → Rolling restart** does the same without updating. How it rolls is set under **Rolling restarts** on the network: the order (followers first, leader first, or by shard name), how many shards restart at once (the leader always alone), a warning in chat before each one, the timeouts, whether to include the proxy, and whether a shard that doesn't come back stops the rollout or is skipped.
- **History:** a week of each shard's TPS, tick time, players, memory and CPU, recorded every minute, as charts. When a shard sits at its memory limit while lagging for most of an hour, it suggests more RAM and applies it in one click. Java fills its memory even when healthy, so memory alone never triggers it.
- **Lag alerts with a profile:** when a shard starts lagging and has spark installed, a 60-second profile is recorded automatically and its link sent with the alert.
- **Daily rolling restart:** pick a time under **Health checks and restarts**. Players are warned 10, 5 and 1 minutes before, then the shards restart one at a time.
- **Clear ground items on every shard** (Power menu): removes items, stuck arrows and XP on all shards after a 30-second warning. Handy after a war.
- **Plugins:** switch a plugin on or off on every shard at once. It shows shards that disagree, or are missing a jar.
- **Backups:** saves Nodes and the worlds and snapshots Redis, then backs up every server at the same moment as one network backup. Restore puts every server back to that moment. It keeps the last few network backups and can run every few hours.
- **Config sync:** pick plugin config files and folders (say `plugins/Essentials/config.yml` and `plugins/Essentials/messages`), edit them on one shard (the Nodes leader unless you choose another), and copy them to every other shard in one click. It shows which shards have a different or missing copy first, and keeps each replaced copy as `<file>.ginjer-old`. Files that must differ per shard are never copied: `reef.yml`, `server.properties`, anything under `plugins/Nodes`, worlds, logs and jars.
- **Database:** one MySQL database for the whole network (a normal Pelican database on the leader's server, from one of your database hosts), so plugins that keep data, such as LuckPerms ranks or an economy, see the same data on every shard. **Set up LuckPerms** points LuckPerms on every shard and on the proxy at it, with changes sent between them over the network's Redis. The page shows the connection details for other plugins.
- **Console:** every shard's and the proxy's log in one place, merged by time and labelled by server, refreshed every 5 seconds. **Run a command** sends one command to any of them at once.
- **Players:** who is online on which shard, with ping and position (read from what Nodes writes to Redis). Message, kick or ban from there. A ban goes to every shard, because Minecraft keeps bans per server, and the ban list shows any shard that is missing one.
- **Activity:** who restarted, updated, synced, banned or changed what, plus every alert and crash, kept for 90 days.
- **Discord:** paste a channel webhook under **Discord** on the network. It posts alerts (a shard down, lag, crashes, failed updates and backups), or everything in the activity log. It never pings anyone.
- **Crash detective:** when a shard goes down or freezes, the panel reads its log and any new crash report and says why: out of memory, a frozen main thread (Paper's watchdog dump), an error in a named plugin, or a Minecraft crash. Plugins are matched by their package names in the stack trace. The answer goes with the alert.
- **Maintenance mode** (Power menu): only the players you list can join. Every shard turns its whitelist on, everyone else online is kicked with a message, and the proxy shows a maintenance MOTD. Ending it puts everything back, and a shard that had its own whitelist keeps it.
- **Plugin updates:** checks every plugin on the shards against Modrinth (by the jar's exact file), Hangar and SpigotMC (by name), and flags shards whose copy differs from the others. Modrinth and Hangar updates install on every shard in one click; SpigotMC ones link to the page.
- **Rebalance shards:** the panel records every minute where players are (time on a lagging shard counts more). From the last week it proposes new borders that share the load evenly, and shows them on a map next to today's. Each shard keeps the area nearest its old one. Applying it stops the network for a few minutes. It copies the land that changes hands from its old shard's world files to its new shard's, since every shard keeps its own copy of the world. Then it pushes the new borders and starts everything again. Changed world files are kept as `.ginjer-old`.
- **Test copy** (More menu): new servers on the same nodes with a copy of every server's files as they are now, joined in a new network with its own Redis and an empty database of its own. Try updates and plugins there first. It starts stopped, with alerts, Discord and backups off.
- **Staff roles:** under Admin → Roles, **Network** has permissions for viewing, controlling (power, updates, maintenance, backups), the console, players, and changing settings. Moderators can get the console and the player list without being root admins.
- **Back up first** (on by default, under Backups): before an update, a rebalance, an undo or a restore, the panel takes a network backup and waits for it to finish. If it fails, nothing else happens.
- **Undo a rebalance:** puts back the world files kept as `.ginjer-old` and the borders from before, with the network stopped. Anything built since on the land that changed shards is lost, so undo soon.
- **Rehearse a rebalance:** makes a test copy and rebalances the copy to the proposed borders, so you can walk the new borders before applying them to the real network.
- **Schedules** (Tools menu): console commands at a time of day or every few minutes, on chosen weekdays, on every shard, the proxy or both. Use them for announcements like "the war starts in 1 hour" every Saturday at 18:00. Offline servers skip it, and a schedule no server could run shows in the activity log.
- **Public status page:** turn it on under **Public status page** on the network. Players get an address (no login) showing whether each shard is up, players online, uptime over 24 hours and 7 days, and outages this week. It's also available as JSON, for a Discord bot or a website. It shows no server names, addresses or error details, and it's cached for 30 seconds.
- **TPS and tick time everywhere:** the network list has TPS, tick time and players per network (the worst shard, from the Nodes heartbeat in Redis, so a long list costs no Wings calls). A **Right now** card on each network shows every shard's TPS, tick time (milliseconds per tick; 50 is the limit for 20 TPS), slowest minute and players.

  ![The Right now card on a network: one shard far busier than the others, with the way to each fix](docs/screenshots/network-right-now.png)
- **Suggestions from those numbers:** it only judges a few minutes of data, never one slow tick. It says when a server is running behind, has little headroom, stutters, carries far more than the other shards, has many entities or block entities, or runs high view and simulation distances, and each suggestion links to the tool that fixes it: the plugin advisor, lag hotspots, the Performance settings or Rebalance shards.
- **Triggers** (Tools menu): "when this happens, do that". Events: a shard goes down, comes back, starts or stops lagging, stops or resumes reporting to Redis, a network backup finishes or fails, players join or leave. Actions: post to the network's Discord webhook, or run console commands (on the shard it's about, every shard, the proxy or all). `{shard}`, `{network}`, `{players}` and `{detail}` are filled in, with plain shard and player names only. A trigger waits its cooldown between runs and runs at most 12 times an hour, there's no "restart a shard" action (restart-on-lag exists, and a restart raises a "down" event of its own), and planned work raises no events. Commands need the console permission, Discord posts only the network's update permission.

  ![Triggers: Discord and command actions for lag, a failed backup and players joining](docs/screenshots/network-triggers.png)
- **Join and leave feed:** switch it on under **Discord** on the network. Once a minute it posts "➕ Steve joined · ➖ Alex left" (by player, so moving between shards is neither), and it feeds the join and leave triggers. After a panel restart it only remembers who is online, and it says nothing when nearly everyone disappears at once (an outage, not a crowd leaving).
- **War mode** (Tools menu): one switch that makes every shard cope better with a big Nodes war, and puts everything back afterwards. Starting it takes a network backup first (if "Back up first" is on), then changes, on every shard, only settings that exist in Reef's `reef.yml` and Nodes' `config.yml`: Reef lowers the view and simulation distance sooner and not as far up again (`lag.dynamic-distance`), clears dropped items, arrows and xp orbs on a timer and keeps fewer per chunk (`lag.entity-clearer`; mobs are never touched), and clears them once right away. Optionally, and only if you fill them in, Nodes' `maxConcurrentAttacks`, `maxAttacksPerTown` and `explodeChests` (chests that survive blasts don't leave a pile of items). Each shard's old values are saved and written back exactly when you end it; comments and every other setting in the files are left alone. Running shards are told to reload (`reef reload`, `nodesadmin reload config`); a shard that is offline uses the new files when it starts, and nothing restarts. The page also has a **checklist** (every shard running, Redis and a leader, Reef everywhere, nobody lagging already, even load, recent backup, fresh world copies, maintenance off, entity count), a **live table** (players, TPS, tick time, slowest tick, entities, chunks and the distances in force per shard) and **Plan a war**, which starts and ends war mode by itself at the times you choose. Each time war mode goes off, the war is kept (minutes, peak players, worst TPS and tick time, minutes with a lagging shard and which shard had most of them), and **Next war** suggests changes from the last few wars, each tied to the numbers behind it: a war that lagged gets one step stricter settings (lower lowest view and simulation distance, lower threshold, more frequent clears) with a **Use these settings** button; the same shard lagging in two of three wars suggests moving a border (Rebalance shards); two smooth wars in a row suggest letting players see further again; a jump in players is pointed out. Only wars run with war mode on are known to the panel, and a war shorter than five minutes says nothing.
  ![War mode: the checklist before a war and every shard's numbers](docs/screenshots/network-war.png)

- **Worlds** (Tools menu): the main world is sharded and each shard keeps only its own area up to date, so **Refresh the shards' copies** copies every chunk from the shard that owns it into the shards that don't, which fixes stale terrain across borders. A shard never receives a chunk it owns, so nothing it saved is overwritten; replaced files are kept as `.ginjer-old`. The whole network is stopped while it runs (a network backup first), and after the first time it only reads region files changed since. **Reset** sets a dimension aside (the Nether, the End, an extra world, which live on the leader): backup, stop that server, rename the folder to `<name>.old-<time>`, start it again, with **Put back** and **Delete** for the old copies. The sharded world itself is never reset or replaced from here, because every shard holds the only current copy of its own area; use a network backup or Rebalance shards for that.

  ![Worlds: the sharded world, the Nether and End, and an old copy from a reset](docs/screenshots/network-worlds.png)
- **Server list** (Tools menu): edit the proxy's message (MiniMessage, two lines, with a preview) and upload its icon (a 64×64 PNG). It writes `motd` in `velocity.toml` and `server-icon.png`, then reloads the proxy (Velocity reads both on `/velocity reload`; checked in its source). Not while maintenance mode is on, which has its own message and puts the original back when it ends.

  ![The server list message and icon as players see them](docs/screenshots/server-list.png)
- **Install a plugin** (Tools menu): search Modrinth and install a plugin on every shard, and on the proxy from its Velocity build. Each server gets the build made for its own Minecraft version (a plugin without one is refused, not installed broken), downloaded by its own Wings, and a server that already has it is skipped. The Modrinth search and version answers are read the way Modrinth documents them; I couldn't reach its API from the build environment, so that part is checked against fakes.
- **Plan** (player analytics): install it from the page above, start each server once, then **Set up Plan** on the Database page points every shard and the proxy at the network database. Plan's tables are all `plan_*` (checked in its source) and LuckPerms' `luckperms_*`, so one database serves both. The keys come from Plan's own `config.yml` and `bungeeconfig.yml` (the proxy's; it has no `Database.Type`), and a config of another version is refused untouched.
- **Metrics for Grafana:** turn it on under **Metrics for Grafana** on the network. Prometheus scrapes `/ginjer-metrics/<token>` (or sends the token as `Authorization: Bearer`): TPS, tick time, players, whether each shard reports, the leader and maintenance, per shard and per network. It reads only Nodes' heartbeats in Redis (cached 15 seconds), has its own token (the status page has another), and has no per-player series. **New metrics token** ends the old address.
- **Promote now:** runs `nda shards promote` on a follower when the leader is down.
- **Velocity servers:** the `[servers]` lines for the proxy's `velocity.toml`. With a proxy in the network, **Push config** writes them for you. It also keeps every comment, puts the leader first in `try`, drops the sample forced hosts that would stop Velocity from starting, sets forwarding to `modern`, and gives every shard the proxy's `forwarding.secret` (through the egg's `VELOCITY_SECRET` and in `paper-global.yml`). Shards on the proxy's node that listen on every interface are reached through Wings' Docker gateway (`GINJER_NETWORK_DOCKER_GATEWAY`, default `172.18.0.1`), and shards on other nodes through their node's address.

![The servers in a network: proxy, Redis and three Reef shards, with the Nodes leader marked](docs/screenshots/servers.png)

| Status | Power |
|---|---|
| ![Status: the Nodes leader and each shard's role and players, read from Redis](docs/screenshots/status.png) | ![Power menu: start, restart, stop or kill the network](docs/screenshots/power.png) |
| **Push config to shards** | **Velocity servers** |
| ![Push result: two shards updated, one skipped because it has never started](docs/screenshots/push.png) | ![The velocity.toml lines for the shards](docs/screenshots/velocity.png) |
| **Shard health** | **Update shards** |
| ![Status with TPS, tick time, players, memory and CPU; one lagging shard in red](docs/screenshots/network-status.png) | ![Update dialog: Reef, Nodes and GinjerMap, where they come from, and the wait between shards](docs/screenshots/network-update.png) |
| **Plugins on every shard** | **Network backups** |
| ![One switch per plugin for all shards; spark is off on one of three](docs/screenshots/network-plugins.png) | ![A network backup of three servers, ready to restore](docs/screenshots/network-backups.png) |
| **Network console** | **Players** |
| ![Every shard's log merged by time, an error in red](docs/screenshots/network-console.png) | ![Players online on each shard with ping and position](docs/screenshots/network-players.png) |
| **Activity** | **Rebalance shards** |
| ![Alerts, a crash explained, and who did what](docs/screenshots/network-activity.png) | ![Load per shard now and with new borders, and a map of where players play](docs/screenshots/network-rebalance.png) |
| **Schedules** | **Public status page** |
| ![Scheduled announcements: a war warning on Saturdays, a vote reminder every 45 minutes](docs/screenshots/network-schedules.png) | ![The public status page on a phone: shards up and down, uptime and an outage](docs/screenshots/status-page.png) |
| **Config sync** | **Shared database** |
| ![Config sync: three plugin files, one different and two missing on other shards; reef.yml refused](docs/screenshots/network-config-sync.png) | ![The network database's connection details after LuckPerms was set up on three shards](docs/screenshots/network-database.png) |

The screenshots come from a test panel with sample data.

### Split a server into shards

**Ginjer → Networks → Split a server into shards** turns one server into a sharded network:

1. **Pick** the server, the players you expect at peak, and optionally the number of shards (by default about 100 players each) and the nodes the new shards may use.
2. **Plan.** It reads Nodes' `world.json` and `towns.json` from the server and splits the world into rectangles holding about the same number of players. Every claimed chunk counts, and more for towns with more residents. Each cut goes across the longer side, on a chunk border, and the outer regions reach the edge of the world, so no spot is left without a shard. RAM per shard is about 2 GB plus 48 MB per expected player, between 3 and 16 GB, with 1.5 GB extra for the leader. Each new shard goes on the chosen node with the most free memory and a free port. Without Nodes data, the area around spawn is split evenly.
3. **Review** the shards, their areas, players, RAM, node and address. Rename them or change their RAM. Then choose your Redis and proxy servers, or let the split create them from installed eggs (for example the community `Redis-7` and `Velocity` eggs). Redis gets a generated password, and the proxy is started once, configured and restarted.
4. **Split.** In the background, it creates a copy of the server for each new shard (same egg, startup and variables, RAM as planned). It packs the original's files (not the Nether, End, logs or cache), and every new shard downloads and unpacks them through a signed link, so this also works across nodes. Then it gives the original its planned RAM, creates the network and pushes the Reef and Nodes settings. The result appears in your notifications.

The original server must be stopped while it's copied. It becomes the Nodes leader and keeps the area around spawn, plus the Nether and the End. Everyone's inventory and position move into Reef's shared player data folder by themselves the first time the shards start (Reef copies `world/playerdata` there, never overwriting).

If a node's address is a private IP, Wings refuses to download from it. Add that address under `api.remote_download.allowlist` in the Wings `config.yml` of the nodes that get new shards.

| Pick a server | The plan |
|---|---|
| ![Step 1: the server, players at peak, shard count and nodes](docs/screenshots/split-server.png) | ![Step 2: three shards balanced from 246 residents in 38 towns, with RAM and ports](docs/screenshots/split-plan.png) |

![The plan step offering to create Redis and the proxy](docs/screenshots/network-split-services.png)

![The notification when the split is done](docs/screenshots/split-done.png)

### Install

1. Download this repository as a zip, then upload the `plugins/ginjer-network` folder as a zip in **Admin → Plugins → Import**, or copy the folder into the panel's `plugins/` directory.
2. Install it in **Admin → Plugins**. That creates its two database tables.
3. The power buttons, updates, backups and splits run in the background through Laravel's queue, and the health checks and scheduled backups run on Laravel's scheduler. A standard Pelican install runs both (the queue worker and the `schedule:run` cron).

Settings (optional, in the panel's `.env`):

| Setting | Default | |
|---|---|---|
| `GINJER_NETWORK_START_STAGE_DELAY` | `10` | Seconds between start or stop stages |
| `GINJER_NETWORK_REEF_CONFIG` | `reef.yml` | Reef's config file, relative to the server folder |
| `GINJER_NETWORK_NODES_CONFIG` | `plugins/nodes/config.yml` | Nodes' config file |
| `GINJER_NETWORK_REDIS_TIMEOUT` | `2` | Seconds to wait for Redis when reading the status |

## Node capacity

**Ginjer → Node capacity** shows, for every node, the memory and disk Pelican has given out against what the node allows (with overallocation), what the machine really uses right now (from Wings), and free ports. For each network it says on which nodes another shard of the usual size would fit, and how many.

![Node capacity: memory and disk given out on a node, and room for more shards per network](docs/screenshots/node-capacity.png)

## Server pages

The plugin also adds pages to every server's own panel. They need the "file update" permission on that server.

### Performance

At the top, **Right now** shows the server's TPS, tick time, slowest minute, players, entities, block entities and loaded chunks, with the suggestions above. For a shard the panel's own minutes are used. For any other Reef server, the numbers come from `reef-metrics.json`, which Reef writes every 5 seconds (it needs a Reef build from after this was added: use **Update shards**).

![Right now on the Performance page: running behind, with the way to each fix](docs/screenshots/performance-live.png)

Below that it reads the server's `server.properties`, `bukkit.yml`, `spigot.yml`, `config/paper-world-defaults.yml`, `reef.yml`, Nodes' `config.yml` and Java start-up flags. For each recommended setting it shows the current value, the recommended one and why.

- **Balanced** only changes things players barely notice. Examples: smoother auto-saves, capped junk entities per chunk, faster explosions and redstone, item merging, Aikar's garbage collector flags.
- **Performance** also trades some gameplay for speed: shorter view and simulation distance, lower mob limits, brainless spawner mobs and so on. Every change players may notice is marked.
- Tick the ones you want, or **Apply all**. The files are backed up in the panel first, and **Undo last apply** puts them back. Changes take effect after a restart (there's a Restart button).
- It knows what each server is. Reef and Nodes settings only appear where they're installed. Turning off compression only appears for servers behind a Velocity proxy, and shard sync batching only for the Nodes leader.
- It never turns off Paper's hopper move event on a server with Nodes. Nodes uses that event to stop hoppers draining protected town chests.
- Java flags keep every flag they don't manage, such as `-Dterminal.jline=false` for the console. The heap is capped at 85% of the server's memory so Java's memory outside the heap fits in the container. Changing the start-up command also needs the "startup update" permission.

The setting names and defaults were checked against the source of Paper 1.21.11 (the commit Reef is built on), Reef and Nodes.

![The Performance page with the Performance profile](docs/screenshots/performance.png)

**Tools** (needs console access):
- **Pre-generate the map:** Chunky generates the chunks within a radius of 0, 0 ahead of time, so exploring doesn't lag. On a shard, only the part it owns is generated.
- **Profile with spark:** a 60-second profile, then a notification with the link.

Both install the plugin from Modrinth the first time; restart the server so it loads, then use them.

![The Tools menu on the Performance page](docs/screenshots/network-tools.png)

### Plugin advisor

Looks at the server's plugins and says what to update, change the settings of or switch off. **Check plugins** reads every jar's own `plugin.yml`, the log and the plugins' config files. **Profile it** (needs the console permission) records a 1, 2 or 5 minute spark profile of the server thread (installing spark the first time) and works out how much of the tick each plugin used. Every suggestion shows the evidence it rests on:

- **Tick time per plugin**, from a profile: a plugin is charged for its own code and for what it waits on (a database call), not for the server calling it. Over 5% is mentioned, over 25% is serious. The profile is read from the file spark saves (`plugins/spark/profile-*.sparkprofile`), then deleted. The reader was checked against a profile built with Google's protobuf library from spark's own `.proto` files (`tests/fixtures/make-spark-sample.py`), not only against this panel's own code.
- **Errors in the log** per plugin (Paper's own wording: "Could not pass event ... to ...", "Error occurred while enabling ...", "Task #... generated an exception"), and plugins that failed to start.
- **What the plugin says about itself:** a required plugin that isn't there (or is only switched off: switch it back on), an `api-version` newer than the server (Paper refuses to load it), no `api-version` or one from before 1.13 (Paper then loads its legacy material support), two jars of the same plugin, and a ClearLag-style plugin next to Reef's own entity clearer.
- **Settings the plugin's own config flags as performance-related:** any plugin's `config.yml` is read, and a setting whose comment talks about lag, TPS, CPU or performance is listed with the author's words. A value is only proposed when the comment says so outright about a true/false setting (EssentialsX's `cancel-afk-on-move`: "Disable this to reduce server lag."). Numbers and everything else are shown, and **Change…** lets you decide.

Nothing here is a list of "bad plugins". **Switch off** renames the jar to `.disabled` (nothing is deleted, and the Plugins page switches it back). It's never offered for a plugin that another plugin needs, nor for Nodes, GinjerMap, Reef or spark, and the panel checks again when you press the button. Updates for plugins found on Modrinth, Hangar or SpigotMC are on the network's Plugin updates page, and the advisor mentions them.

**Change a setting** edits one value of any plugin's `.yml` config: pick the plugin, the file and the setting (dots for sections), see what it is now, and set it. The type comes from the current value (true/false, whole number, number or text). Comments and the order of the file stay exactly as they are, and the result is parsed again and compared with the old file: if the edit would change anything but that one value, it's refused and nothing is written. Lists, empty sections and files other than `.yml` are refused with a pointer to the file manager. The file is backed up first (**Undo last change** puts back this server's file from before the last setting change, and shows what it will undo; it doesn't touch the Performance page's backups, and a change made on every shard is undone on each shard separately). With the network permission, **On every shard** changes it on all shards, and if Config sync keeps that file the same, it's changed on the sync's source shard and synced so the next sync doesn't undo it.

![The plugin advisor: where the tick time went, findings with their evidence, and settings the plugins flag](docs/screenshots/plugin-advisor.png)

### Lag hotspots

**Scan now** asks Reef (`/reef entities`) for the chunks with the most entities and block entities, and lists them worst first. Each chunk comes with its coordinates (click to copy a `/tp`), the Nodes town and nation that own it, and what's in it, for example "zombie ×270, item ×30" or "hopper ×150". Mob farms, item piles and hopper chains are the usual causes. **Clear** removes ground items, stuck arrows or experience orbs after a 30-second warning; mobs are left to their owners. This page needs Reef.

**Tools → Pre-generation progress** estimates how much of an area Chunky has generated, from the world's region files.

### Plugins

Every jar in `plugins/` with an on/off switch. Off renames `X.jar` to `X.jar.disabled`, so the server skips it. On renames it back. Nothing is deleted and the plugin's data folder stays. It warns when a switch breaks the Nodes stack, for example Nodes on but the Kotlin runtime off. Changes take effect after a restart.

![The Plugins page: two plugins switched off, one back on, and a warning](docs/screenshots/plugins.png)

### xc / xv configs

A form for the xc and xv config files: swords, armor, shields, bows, guns, ammo, vehicles and the rest of `plugins/xc/` and `plugins/xv/vehicle/`, plus `config.toml` and the `presets/` folders. Pick a file and every option it has is a field, with its description and example values. Options the file doesn't set are listed after the ones it does, empty: fill one in to add it, clear one to remove it (the plugin falls back to its default).

- **Saving only changes what you changed.** The file is re-read first and the changed keys are patched in place, so comments, other keys and their order stay as they are, and so does anything somebody else saved meanwhile.
- **Every save keeps a copy.** The file as it was just before the save is written next to it as `<name>.toml.bak` (not a `.toml`, so neither the plugins nor this list load it). **Undo last save** swaps the two, so pressing it again redoes the change. Only the latest save is kept.
- **Reload** sends `/xc reload` and `/xv reload` to the running server.
- The options and descriptions come from schemas bundled in `resources/schemas/`, generated from the shipped config files by `tools/schema/gen_schema.py` in the ginjer-xc-xv repository (`python3 tools/schema/gen_schema.py --copy-to <this repo>/plugins/ginjer-network/resources/schemas`, then delete the extra `taplo.toml`). Keys the schema doesn't know still show up if the file has them.
- Table lists such as `[[element]]` in a vehicle, and values the form can't show (dates, mixed arrays), are left alone: edit those in the file editor.
- A file can start with `extends = "preset"` to only list what differs from a preset (xc and xv read it, the form leaves that line as it is).

Needs the file update permission, like the Plugins page. **Reload** also needs the console permission, since it runs console commands.

One limit: changing a list that the file writes over several lines rewrites it on one line, so comments written inside that list are lost. Every other line of the file stays byte for byte.

## Setting up a sharded network

1. **Redis:** create a server from a Redis egg (for example the one in [pelican-eggs/database](https://github.com/pelican-eggs/database)) and give it a password.
2. **Proxy:** create a Velocity server (Pelican's Velocity egg). Note its forwarding secret.
3. **Shared player data:** in **Admin → Mounts**, create a mount from a host folder such as `/srv/reef-shared` to `/reef-shared` in the containers. Attach it to the shard egg and the node. Reef keeps every player's inventory and position there, so all shards must see the same folder. Shards on different machines need a network share at that host path.
4. **Shards:** import `eggs/egg-reef-shard.yaml` in **Admin → Eggs → Import** and create one server per shard. Set the same Velocity secret on each, plus a GitHub token if your Nodes repository is private. Give each shard a copy of the **same world folder, including `uid.dat`**.
5. Start every shard once so Reef and Nodes create their config files, then stop them.
6. **Network:** in **Ginjer → Networks**, create a network, paste the regions and the Redis address, and add the servers. Mark one shard as the leader.
7. Start the proxy once so Velocity creates its files, then **Push config to shards** (it fills in the proxy's `velocity.toml` too) and **Power → Start network**.

See Reef's `SHARDING.md` and Nodes' `SHARDING-DESIGN.md` for what sharding does and its limits.

### The Reef shard egg

The installer downloads:

- **Reef** from `REEF_JAR_URL`. The default is the newest `main` build, from Reef's `dev-main` release. Leave it empty to upload your own jar as `server.jar`.
- **Nodes and GinjerMap** (`nodes.jar`, `ginjermap.jar`) from a release of `NODES_REPO`. The default is `dev-master` of `ginjerul/ginjer-nodes`. A private repository needs `GITHUB_TOKEN`, a fine-grained token with read access to that repository's contents.
- **The Kotlin runtime** Nodes needs, from `KOTLIN_RUNTIME_URL`, if set.

Each time a shard starts, Pelican sets the shard's port, `online-mode=false` and Velocity modern forwarding with the secret in `config/paper-global.yml`.

## Tests

Every push runs all of the tests below on GitHub Actions (`.github/workflows/tests.yml`), inside a real Pelican install. `tests/fixtures/nodes-world.json` and `nodes-towns.json` are a made-up Nodes world (12 towns) for the split tests.

The region checks and the Nodes config editor run without a panel:

```bash
php plugins/ginjer-network/tests/services-test.php <panel>/vendor/autoload.php [path/to/nodes/config.yml]
```

The optimizer (on the config files in `tests/fixtures/`, plus Nodes' real `config.yml` if you pass it) and the split maths (coverage, balance, chunk borders, RAM rules) run without a panel too. The autoloader needs `symfony/yaml` and `illuminate/collections`, which a panel's `vendor/autoload.php` has:

```bash
php plugins/ginjer-network/tests/optimizer-test.php <vendor/autoload.php> [path/to/nodes/config.yml]
php plugins/ginjer-network/tests/velocity-test.php
php plugins/ginjer-network/tests/health-test.php
php plugins/ginjer-network/tests/tools-test.php <vendor/autoload.php>
php plugins/ginjer-network/tests/network-tools-test.php <vendor/autoload.php>
php plugins/ginjer-network/tests/tomldoc-test.php
php plugins/ginjer-network/tests/configs-test.php
```

The two config tests check the in-place toml editor against Python's `tomllib` on real xc/xv files (`tests/fixtures/toml/`, expected values from `make_expected.py`) and the form rows built from the bundled schemas.


```bash
php plugins/ginjer-network/tests/split-test.php <vendor/autoload.php> [world.json towns.json]
```

The end-to-end tests run inside a real panel with the plugin installed, with Wings faked. It creates a node, servers and a network inside a database transaction and rolls everything back at the end:

```bash
cd <panel>
php plugins/ginjer-network/tests/panel-test.php [path/to/nodes/config.yml]
php plugins/ginjer-network/tests/ops-panel-test.php
php plugins/ginjer-network/tests/configs-panel-test.php
GINJER_EGG=<repo>/eggs/egg-reef-shard.yaml php plugins/ginjer-network/tests/split-panel-test.php <world.json> <towns.json>
```

## License

[AGPL-3.0](LICENSE), like Pelican Panel. If you change this plugin and let other people use your panel, you must offer them the changed source.
