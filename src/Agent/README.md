# Agent endpoint (LAC-34)

What LAC offers the LaserMaxx PC agent (`lac-agent`, protocol: `Libraries/lacAgent/docs/protocol.md`, version 0). The code is
in `src/Agent/` (protocol, state, result upload) and `src/Devices/` (the device registry shared with LAC-37).

## Devices and tokens (ADR-P18)

Every external device is a row of `devices` (`type`, `name`, `id_system`, `token_hash`, `created_at`, `rotated_at`,
`revoked_at`, `last_seen_at`). `type` is `agent` today; the kiosk and NFC tablets and the vest readers (LAC-37) are
further types of the same registry. An agent is registered for exactly one system, and a system has one active agent (a unique index over a generated column of the
non-revoked agents, so two registrations racing cannot both succeed).

A token is `<device id>.<43 base64url characters>` (256 random bits) and travels in `X-Device-Token`. Only the SHA-256
of the secret part is stored; the token is printed once, when it is issued. Rotating replaces the hash (the old token
stops working at once), revoking keeps the row and frees the system.

```sh
php bin/console agent:register <system id or name> [name]   # prints the token once
php bin/console agent:list [--revoked]                      # registry and connection state
php bin/console agent:rotate <agent id>                     # new token, old one dead
php bin/console agent:revoke <agent id>
```

The token fixes the system: `hello.system` must be the id or the name of that system, so an agent cannot speak for another one.

## Transport: HTTPS, not WebSocket

LAC runs on stock RoadRunner PHP workers, which serve one request at a time and cannot terminate the WebSocket the draft
protocol proposes (`GET /api/agent/v0/connect`) without a second long-lived process. LAC therefore carries the same
messages over plain HTTPS calls, authenticated like the result upload:

`POST /api/agent/v0/messages`, `X-Device-Token`, body: the agent's messages, one JSON object per line (NDJSON). The answer
is `application/x-ndjson`: LAC's messages for them, in order.

| agent sends | LAC answers |
|---|---|
| `hello` (`v` 0, `system`, `agent`, `machine`, `run`, `console`, `capabilities`) | `welcome` (`session`, `v`, `time`, `heartbeatSeconds`), or `error` `unsupportedVersion` / `invalid` (the token is for another system) |
| `ping` | `pong` with the same `at` |
| `state` | nothing; the last state is kept for the UI |
| `result` | nothing; the last one is kept for the UI |
| anything before `hello` | `error` `invalid` ("Send hello first") |
| a line that is not JSON or has no `type` | `error` `invalid`; the other lines are still handled |
| an unknown `type` | nothing (skipped) |

The messages of one device are handled one body at a time (a lock per device), so a slow worker cannot overwrite a newer
state with an older one. A call with a missing, malformed, rotated-away or revoked token gets `401`. The agent posts a batch (its `state` and a
`ping`) every `heartbeatSeconds`; there is no connection to close. LAC counts every message as a sign of life and shows
the agent offline when it was silent for twice the heartbeat (`agent.heartbeatSeconds`, default 15).

## Commands to the agent (LAC-34)

`load`, `loadStart`, `start`, `end`, `status`, `retryDownload`, `cancelDownload` (and `update`) are sent by
`App\Agent\Commands\AgentCommandService::send($systemId, $type, $params)`, which queues the command in a Redis list of the device
and waits for the agent's `reply` (blocking pop of a list per command): 30 s, 3 s for `status`, the old timeouts of `LMXController`.
It refuses at once (`AgentUnavailableException`, a `ConnectionException`) when no agent is registered for the system or it has not
been heard from for twice the heartbeat. A failed reply (`ok: false`) comes back as `<code>: <message>`, as the console's own text did.

- **Long poll.** `POST /api/agent/v0/messages?wait=<seconds>` (at most 50) with an **empty body** is the agent's poll: it counts as a sign
  of life, and when LAC has nothing to say the request is held in a blocking pop (`BLPOP`) of the command list of the agent's
  **session** until a command is queued or the time is up; then it answers with the command (`200`, empty body after a timeout). The
  device lock of the messages endpoint is not held while waiting, so the agent's other requests go through. A request with a body (the
  heartbeat) is answered at once, with the commands that wait, whatever its `wait`. A device that never said `hello` is not held.
- **Sessions.** The commands of a device are kept per session (`welcome.session`). A new `hello` ends the old session: its commands are dropped
  (a stale `start` is never replayed) and a poll of the old session that still waits is woken and ends empty, so it can never take the first
  command meant for the new one. A command whose caller stopped waiting is not handed out either; the caller's own timeout covers the rest.
- **Capacity.** Every held request occupies one RoadRunner HTTP worker for up to `wait` seconds. The shipped `.rr.yaml` starts 5 workers and
  its dynamic allocator may add up to 25 (`max_workers`), with `exec_ttl: 60s` for a single request (hence the cap of 50 s). The pool must be
  larger than the number of connected agents plus the normal load: one agent is fine at the start size, more than a few rely on the allocator
  spawning workers (2 at a time) while the polls hold the rest, so size `num_workers` for the agents you run. A proxy in front must allow 60 s
  idle (the shipped nginx has `proxy_read_timeout 300`). A caller of a command holds a worker for up to its timeout, as the TCP call did.
- **`GameControl`** (`/control/*`) drives the console through a `ConsoleGateway`: the TCP control app (`LMXController`, the default) or
  the agent. The agent is used only when `FEATURE_AGENTCONTROL=true` **and** an agent is registered for the system, so the switch is per
  system; an agent that is registered but offline is a `503` (for `load`, `start`, `stop` and the rest; `/control/status` catches every exception and answers `500` as it did with the TCP app), never a silent fallback. `status` is read from the last `state` while it
  is fresh (within twice the heartbeat) and asked for otherwise.
- **The `load` payload for now**: `mode` (the profile name) and the content of the load file LAC wrote (`0000.game`, base64 in `game`, the name
  in `gameFile`, read from the same directory the game loader writes it to; left out when the file is missing or over 512 KiB). The profile writing and the new loading flow (LAC-40) come later.

## Live events (LAC-90, ADR-P19)

`liveEvent` messages (`seq`, `at`, `gameSeq`, `game`, `event`, `data`; events `phase`, `remaining`, `hit`, `ranking`,
`peers`, `scores`, `power`, `pods`, `lives`, later `podHit`, `card`) are taken by `App\Agent\Live\LiveEventIntake`, one batch per request:

- The envelope is the one of AG-30 (`lac-agent` `docs/protocol.md`, branch `feat/ag30-live-feed`): `seq`, `at` (when the agent
  *observed* the event), `gameSeq`, `game`, `gameStart`, `partial`, `dropped`, `merged`, `event`, `data` (at most 64 KiB).
- `seq` numbers the events of one run of the agent (`hello.run`). An event at or below the last `seq` is a repeat (the agent
  resends a batch whose answer got lost) and is ignored; a jump is a gap and is counted in `lostEvents` of the system and
  of the game. The first event LAC sees of a run is never a gap. `dropped` (events the agent discarded unsent, the only way a hit is lost
  without a broken connection) and `merged` (snapshots replaced by a newer one, harmless) are running totals, kept at their
  highest value per run and shown at `/api/live/{id}`.
- An event that arrives more than 10 s after the agent observed it is a replay of the agent's buffer; the published update says
  `replayed`. `game` and `gameStart` of the game state match it to the result file imported later; `partial` says the feed
  joined a game late.
- The **state per game** (`LiveGameState`: phase, start, planned end, remaining seconds, hit count, the last ranking, scores
  time, lost events) is rebuilt from the events and kept in Redis per system, run and `gameSeq`. The newest `gameSeq` is the
  current game. A `results` or `idle` phase marks a game ended.
- The **last 1000 events** of a game (without rankings, which are as large as a player list) are kept in a Redis list;
  none falls off while the game is in its hidden end, whose events the public is not to count.
  Every live key expires after 6 hours, so nothing grows without bound.
- `GET /api/live/{system id}` returns the state of the feed (run, last `seq`, lost, dropped and merged events, the bus peers) and of
  the current game including the last ranking; `?events=1&after=<seq>&limit=` adds the kept events. It is public like the gate
  screens: the owner decided (D-118) that names, LaserLiga codes, ranking and game information are public everywhere and the
  internal identifiers it carries are not secret. The ranking is stored for 6 hours only and never logged.
  In the hidden end of a game `game` is null, `view` and `events` hold only the picture from before it (or nothing of the game, when
  none was seen), unless asked with `?full=1`.
- **Publishing**: every new event, also `peers` and one that cannot be placed in a game (then `gameSeq` is null), goes to a `LiveEventPublisher` (topic `lac/live/<system id>`, envelope `type`, `system`,
  `run`, `gameSeq`, `event`). `MercureLiveEventPublisher` sends it to the Mercure hub; without a hub or a publisher key
  the update is dropped and the screens read the state above.
- No static state: the intake, the store and the publisher are stateless services over Redis, safe in a RoadRunner worker. A resend
  can arrive while the first request still runs on another worker, so a batch is read, decided and written under a lock per
  system (`symfony.lock.factory`), and the system state, the game states and the event lists are written in one Redis
  transaction, the system state last. Events observed before a new `hello` are handled before it, as part of the old run.
- Times LAC stores (`updatedAt`) are UTC with a `Z`.

The bus delivers 90 to 97 % of the hits, so the live feed is a view; the score is always the result file.

## Stored events and timelines (LAC-92)

What the live state forgets after 6 hours is kept for every game (`App\Agent\Timeline`):

- **On arrival** the intake writes `phase`, `hit`, `power`, `pods`, `lives`, `noShots` and `podHit` to `live_events` before it confirms
  the batch (one insert, unique by system, run and `seq`). If that fails, the request fails and the agent sends the batch
  again. A `ranking` (player names), `remaining`, `scores` and `peers` are not kept.
- **At import** `GameTimelines::attach()` takes the games of the feed with the file's name that started within 5 s of the
  result's start (one without a start, after an agent restart, only when every event lies inside the played time), builds
  the timeline (`TimelineBuilder`) and saves it to `game_events` and `game_timelines` under the game's code, replacing what
  was there. Events that arrive later rebuild it, also when none of them had arrived by the
  import (an outage of the agent): matched by the same rule, once per batch. A failure is logged and never fails the import.
- **Time**: `t_ms` is from the start of the result file. An event's time is the agent's observation (`at`, UTC); a console
  time counts only for how long before the observation it lies, modulo 15 minutes, and only when that is more than 2 s
  (a power told late). Midnight and the change of summer time cannot move anything.
- **Rows**: a hit by a mine (unit 53 to 60) is a `podHit` of the pack, a hit on a mine a `hit` with the unit as target; a
  `late` hit counts but has no usable time; every minipod of `pods` is a `pod` row; a `noShots` of a pack that had already
  hit another is a `status` row (no shots yet: the pack dropped out), one before its first hit is no row. Vests without a result keep their
  events. Nothing derived (scores, lead changes) is stored.
- **Cleanup**: the job `liveEventsCleanup` removes kept events after 30 days and logs how many fitted no imported game.
  The timelines stay.

## Live screens (LAC-91)

Two screens draw the live state. `HubLiveSource` (`assets/js/includes/liveFeed.ts`, the only place that knows the
transport) reads `GET /api/live/{system id}`, at once when the hub pushes an update of the system, else every second.

- **`view`** in the answer of `/api/live/{id}` is `App\Agent\Live\LiveGameView`: the phase, the remaining time (to the planned end of the
  console, else from the last `remaining` checkpoint), the seconds to the start while the players enter, whether the feed is stale (nothing
  heard for 10 minutes), and each player's and team's hits, deaths, streaks and approximate score. The bus carries no scores: `LiveScores`
  computes them from the hits with the `ScoreCalculator` of lsr/lg-domain by the rules `ResultFileLiveRules` reads from the running game's
  result file. Without rules, or for a game whose points depend on more than hits, there is no score. Not every hit arrives, so the result
  file stays the score. Units from 53 on are mines, not players (`LiveScores::FIRST_MINE`): a hit on one counts for nobody, one by a mine
  is a death.
- **Powers** (`power` events, from the console's log: the bus says nothing of them): one per pack, a new one replaces the old. A shield
  lasts until the next hit on its pack or its "off"; spy and stealth 30 s, blast 20 s when no "off" comes (`LIVE_SPY_SECONDS`,
  `LIVE_STEALTH_SECONDS`, `LIVE_BLAST_SECONDS`). Every "on" adds `SCORING[16]` to the live score, except a team's pickup
  marked `unconfirmed`: nothing has shown that the pack got it, so it counts and shows only once the pack's "off" or
  `lives` confirms it, with the time of the pickup. The power of a `stray` pod (no hit on it was reported) takes no time
  from the pod's profile. Console times are local and zoneless and are read in LAC's time zone.
  A pickup only a minipod told of is `unknown`: it comes late, with the time of the pickup, and any "off" ends it. A `pods`
  event, once per game, gives how long the powers of each minipod last; the times above are the fallback. When every pack
  of a team gets the same power from one pod at once, the hit log writes one row for the team. A `lives` event (a hit
  base) writes its own row. The names of the mines are those of `MINESTYLE` in the game file.
- **Hidden end**: from the minutes set on the live gate screen (`GateLiveHiddenEnd`, default 1, 0 = off) before the end of a game until
  its results, the gate page, `GET /api/live/{id}` and the hub tell nothing later than that moment; the staff panel shows everything.
  The state keeps the picture of the last moment before it (`LiveGameState::freezing()`, decided by the first event in the hidden
  end): the screen shows it frozen under a blur with the clock and a box over it, and the API gives that picture and the events up to
  it. A game first heard of in its hidden end has no picture: only the clock and the team names.
- **Dead time**: a hit pack is out for the `HitTime` of the game file (`STYLEX[0]`; `ASSISTEDSTYLE[6]` for assisted
  players, unknown for special ones). `view.players[].deadFor` is the rest of it at the time of the answer, counted from the console's
  time of the hit (`hitAt`); null without a known time or outside a running game.
- **Gate screen** `gate.screens.live_game` (`LiveGameScreen`, `templates/gate/screens/liveGame.latte`, `assets/js/gate/liveGame.ts`):
  clock, players as on the regular results (coloured names and LaserLiga avatar; titles up to 12 players, two columns without them
  from 13), teams and the last hits. A player whose pack is out is flashed and dimmed, and flashes twice in the team's colour on the way back (100 ms in all). Lead changes,
  a team closing in, streaks and the last minute take the place of the tip at the bottom for 4 s and stand in the hit log at the game time of the hit that made them
  (`assets/js/includes/liveNotices.ts`). LAC stores no notices: the tab keeps those it has seen over a reload of the page. It is assigned to a trigger like any gate screen (the installer adds it to the default
  gate under *game playing* when nothing is set there) and is active only while `LiveGames::current()` finds a game in the phases `entry`,
  `playing`, `over` or `results` on a system of the gate that is not stale, or one that waits for its results.
- **What the gate shows** (`Gate::getCurrentScreen()`), on a gate with the live screen under *game playing* or as its default: a custom
  event, then results asked for by the staff (`TMP_GAME_RESULTS_TIME`, unless a load or idle call clears them), then the live game, then
  the imported games. The live game takes over once it is `playing` and the agent is heard from; at loading (`setup`) and arming
  (`entry`) the results of the last game stay. From the end of a game until its results are imported, at most `GAME_RESULTS_TIME`, the
  live screen stays on the ended game (`idle` included) and reports no missing heartbeat. The import ends the wait, as does a
  result file without results (nobody shot) (`LiveEventIntake::resultsImported()`, by the file name and the start of the game). On a gate of more than one system, another game
  loaded or running goes before an ended one that still waits. The intake triggers `gate-reload` when a game
  starts to be played. The imported result of the game is recognised by the file name the events carry.
- **Operator panel** on the control page (`templates/pages/new-game/helpers/livePanel.latte`, `assets/js/pages/newGame/livePanel.ts`): the
  connection state of the system's agent (`GET /api/agents`), phase, clock, ranking and the lost, dropped and merged event counters. It
  starts polling only for a system that has an agent and folds its body away while no game is in the arena.

## Result upload

`POST /api/agent/v0/results` with the raw `.game` file as the body and the headers `X-Device-Token`, `X-Result-File`,
`X-Result-Hash` (SHA-256 hex) and `Idempotency-Key` (ignored; the hash is the key).

The file takes the same path as one the directory scan found: a `result_file_imports` row for
`<results dir of the system>/<file>` (`agent://<system id>/<file>` while the system has no results directory) and an
`ImportResultFileCommand` with the content inline, queued as a job. `?process=sync` imports before answering.
When the share is scanned too, both paths meet in the same row; the scanner treats a file whose content is already imported
(or read and skipped) as unchanged even though its modification time differs from the upload's (`unchanged-content`), so a game
is not imported twice. The identity of an upload is its content: the same bytes already done under another file name are a
`duplicate` too.

| Answer | Meaning | Agent |
|---|---|---|
| `202` `queued` | accepted, import queued | uploaded |
| `201` `imported` (`game` code, only with `process=sync`) | imported | uploaded |
| `200` `duplicate` | the same bytes are imported (under any name), or queued less than 5 minutes ago | uploaded |
| `200` `skipped` + `event` (`process=sync`) | read and not stored: `empty`, ... | uploaded |
| `400` | not a result file name, empty body, or the load input `0000.game` | rejected for good |
| `413` | over 512 KiB (checked before the body is read; messages: 8 MiB) | rejected for good |
| `422` | the name has `_error` in it (the console's error dumps), or the parser of the system cannot read it | rejected for good |
| `503` | another worker holds the file's import lock, or a newer version took the row: not imported by this call (`process=sync`) | retried |
| `412` | the body does not match `X-Result-Hash` (damaged in transit) | retried |
| `401`, `403`, `500` | no valid token, device without system, import or queue error (the agent gets a generic message; the detail is in the log, and the row is marked failed so the retry is queued again) | retried |

**A game with no downloaded packs is accepted (D-105).** It is a finished game, so it ends the running game state: the
importer clears `<system>-game-started` and `<system>-game-loaded` when they hold that file, and triggers `game-imported`
(`count` 0, `empty` true) so the screens reload. Nothing is stored, as before.

## Packs

`src/Packs/` keeps what is known about each pack of a system (`config/migrations/packs.neon`) and shows it on the new
game page, after a game and on `/settings/packs`:

- **Lost results** come from the result file at import: a loaded vest (`PACK`) without its `PACKX` row. A later version
  of the file replaces what was recorded.
- **Drop-outs** are the `status` rows "no shots yet" of the games' stored timelines (above): the console's "pack N fired
  no shots yet" from a pack that had already hit somebody. So they show once the game is imported (late events rebuild
  the timeline), and not for a game whose result was never imported.
- **Battery levels** (0-9) come from the `packs` message. They need the agent to read the console's pack table, which it
  cannot while the console runs; without them the battery column and signs are simply not there. A pack that sent no
  results keeps its old level, so LAC shows that level as the last known one.
- The staff can say a pack was charged (hides the battery sign until a newer value) or repaired (starts its history
  anew). The warning levels (charge at 7 and below, empty at the console's level) are set on the overview.

Lost results are noted from every imported file, with or without an agent. The pages show them for a system with an
agent, or one that has battery readings or drop-outs stored from an agent it had; other systems show nothing new. Nothing
ever blocks a game.

## Connection state

`GET /api/agents` lists every system with the state of its agent: `none` (no agent registered), `offline` (registered, not
heard from for twice the heartbeat, or never), `online`, with the agent version, the console state and phase, the game,
the queue the agent reports and the last result. The settings page of a system shows the same in one line. The state is in
Redis (`lac:agent:<device id>:connection`, kept 7 days), shared by every worker.

## Answers to the open questions of the protocol draft

| # | LAC |
|---|---|
| 0 | Custom CA (D-105), no pinning. |
| 1 | HTTPS only (above); `result.data` on the stream is not used (`capabilities` without `resultData`). |
| 2 | `/api/agent/v0/results`; files the parser rejects are `422`. |
| 3 | `hello.system` is the system's id or name; one token per PC (per system). |
| 4 | Heartbeat 15 s, offline after twice that. |
| 6 | Imported (the game ends the running state), not dropped. |
| 8 | `queued` is not needed. |
