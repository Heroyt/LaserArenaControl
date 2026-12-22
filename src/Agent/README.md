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
  system; an agent that is registered but offline is a `503`, never a silent fallback. `status` is read from the last `state` while it
  is fresh (within twice the heartbeat) and asked for otherwise.
- **The `load` payload for now**: `mode` (the profile name) and the content of the load file LAC wrote (`0000.game`, base64 in `game`, the name
  in `gameFile`, read from the same directory the game loader writes it to; left out when the file is missing or over 512 KiB). The profile writing and the new loading flow (LAC-40) come later.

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
