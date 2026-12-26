# The production images

`docker/Dockerfile` builds two images from one source, both public:

| Target | Image | Holds |
|---|---|---|
| `production` (default) | `laser-arena-control` | the finished application, its PHP dependencies, assets, texts and version; RoadRunner |
| `web` | `laser-arena-control-web` | nginx with `assets/` and `dist/` of the same build |

Nothing is downloaded or built when a container starts: no git, Composer, Node or compiler is in them. The `dev`
target is for `docker-compose-dev.yml`, which mounts the checkout.

## What an installation keeps

| Path in the container | Holds |
|---|---|
| `/var/www/upload` | uploads and the theme generated from the settings (also mounted in `web`) |
| `/var/www/private` | `config.ini` (written on the first start when missing), optional `config.neon` |
| `/var/www/logs` | logs |
| `/var/www/lmx`, `/var/www/lmx6` | the console share: result files, load files, music |
| `/var/www/.env` | the configuration (`.env.example`) |

Everything else belongs to the image. Never mount a volume over the code, `assets/` or `dist/`: it would hide the new
release behind the old one.

The database password has no default: set `DB_PASSWORD`.

## Start

`/usr/local/bin/lac-start` (`docker/production/start.sh`): creates the folders, gives the volumes to `www-data` and
continues as that user (`LAC_RUN_AS=root` for a mount whose owner cannot change), waits for the database, runs
`bin/console install` (schema and **missing** basic data), clears the caches, generates the theme and runs RoadRunner.

- A database that does not answer within `LAC_DB_WAIT` (120 s) ends the container, and Docker starts it again.
- A failed installation step is logged as `[lac-start] ERROR` and the application starts anyway: read the log after
  every update.
- **Do not stop or restart the container while it updates the database** (the first start of a new release, until it is
  healthy). A stop waits for the running step, but after 40 s (`stop_grace_period`) the container is killed with it.
- RoadRunner that fails three health checks ends the container. After a stop or restart it has 35 s to finish its
  requests and jobs.
- RoadRunner logs one JSON record per line at `info`. `RR_LOG_LEVEL=debug` in `.env` shows more.

## The console share

A share that is missing or not writable inside the container is a warning, not a stop: LAC runs without it and uses it
once it is back. It must be writable by `www-data` (uid 82): give a CIFS mount `file_mode` and `dir_mode` that allow it,
or a directory of this computer a fitting owner or mode. The start takes over only what `root` owns there (what an older
installation left); what another user owns, such as a Samba user, stays as it is.

A share that **Docker** mounts (a volume with `driver_opts`, see the compose file) is different: when the console's
computer does not answer, Docker cannot create the mount and does not start the container, and it does not try again by
itself, also not after a restart of the computer. Run `docker compose up -d` once the console is on. An arena where the
console is often off mounts the share on its computer instead (for example with `autofs` or systemd's automount) and
gives it to `php` as a directory, `/srv/lmx:/var/www/lmx:rslave`.

## The running version and updates

The version is shown at the foot of every page and lies in `build.json`: the Git tag on the commit the image was built
from, without one `next-<short commit>` (an image built by hand without `--build-arg LAC_VERSION=…` says `dev`). There is
no update from inside the application: an update is a new image.

1. Note the current `LAC_IMAGE` and `LAC_WEB_IMAGE` lines of `.env`; back up the database and `upload/`.
2. Set both to the new release, `name:version@sha256:digest` (`docker buildx imagetools inspect name:version` shows the
   digest).
3. `docker compose pull && docker compose up -d`, then read `docker compose logs php` and open the application.

Back: put the noted lines back and `up -d`. A release that changed the database may need the backup too: the schema only
moves forward.

The restart button of the application restarts the container, nothing else.

An arena that mounts its own `/etc/nginx` passes requests to PHP as the image's `locations.conf` does, so that an update
needs no restart of `web`:

```nginx
resolver 127.0.0.11 valid=10s;
set $php php:9000;
fastcgi_pass $php;
```

With `fastcgi_pass php:9000;` nginx keeps the address of the replaced container: `docker compose restart web` after it.

## Checking the images by hand

Run `check-image.py` and `smoke-test.sh` **after every change of `docker/Dockerfile`, before it is merged**: Jenkins
runs neither, a pull request builds no image, and what a build of `next` publishes is public at once.

```bash
docker build --target production -t lac:local -f docker/Dockerfile .
docker build --target web -t lac-web:local -f docker/Dockerfile .
python3 docker/check-image.py lac:local lac-web:local                # every layer: no secret, no arena's data
python3 docker/check-image.py --self-test lac-web:local              # after a change of the check itself
sh docker/smoke-test.sh lac:local lac-web:local                      # empty database
sh docker/smoke-test.sh lac:local lac-web:local path/to/copy.sql.gz  # a copy of a real database, never published
APP_IMAGE=lac:local WEB_IMAGE=lac-web:local docker compose -f docker-compose.ci.yml up -d --wait
APP_IMAGE=lac:local WEB_IMAGE=lac-web:local docker compose -f docker-compose.ci.yml run --rm http-smoke
```

`composer install` in the build is anonymous; a GitHub token may be passed as a BuildKit secret
(`--secret id=composer_auth,env=COMPOSER_AUTH`), never as a build argument.

## Publishing

The `Jenkinsfile` publishes the images of `next`, on eSoul's shared `lsrPipeline`, to the public registry
`rg.fr-par.scw.cloud/laser-arena` with the credential `laser-arena-registry` of the Jenkins job. It is one line, and
versions come from Git tags on the commit:

`deploy: [[branches: ['next'], tags: ['next']]]`

**What was public once stays public:** anyone may have pulled an image, and deleting it does not take it back.
`deploy: []` switches publishing off.

- A build of `next` that changes more than documentation, or whose commit has a Git tag, builds both images for
  amd64 and arm64, pushes them under a `smoke-…` tag of its own and runs `docker-compose.ci.yml` with the pushed digests
  and its `http-smoke` checks. Pull requests build no image.
- Only after green checks do `next` and every Git tag on the commit move onto exactly those images (stage `Release tags`).
  A failed build moves none of them. **Nothing may ever refer to a `smoke-…` tag:** a nightly clean-up deletes them,
  except the five newest per image, those younger than a day and whatever `next` or a version also carries.
- Of several Git tags on one commit, the highest version is the one the application shows.
- A later build of the same commit moves its tags, and the registry cannot forbid that: an arena pins version and digest.
  No build moves a `stable` tag.
- Tag commits of `next` only. `stable`, `staging` and old commits of `next` hold a GitHub workflow that publishes to
  Docker Hub on any tag.

## Moving an arena from the old layout (`heroyt/laser-arena-control`)

The old stack keeps the application in a volume over `/var/www` and fetches code at every start. The new one is **a new
compose project beside it**, in a directory of its own: image and code arrive together, and the old stack stays
untouched for going back. Do not move the old stack in place, and do not switch a running installation to the new image
with its old volumes. The commands name the services of the repository's old compose file (`db`, `php`, `web`).

### Days before

In the old stack's directory:

1. Note the code that runs: `docker compose exec php git rev-parse HEAD`.
2. Look for files that exist only in the code volume: `docker compose exec php git status --ignored` and
   `docker compose exec php git submodule foreach git status --ignored` (local edits, result files under `lmx/`,
   anything a person added). Copy what matters.

In a new directory:

3. Save `docker-compose.arena.yml` there as `docker-compose.yml`.
4. Write `.env`: the old one (the mounted file, or `/var/www/.env` of the code volume), plus:
   - every variable under `environment:` of the old `php` service (`APP_NAME`, `FEATURE_*`, …), except `DB_*` and
     `LAC_VERSION`: the new compose file does not set them;
   - `DB_PASSWORD`, a new one for the new database;
   - the two Mercure keys and the two image lines.

   And remove:
   - every other `DB_*` line (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_DATABASE`, `DB_USER`, …): the old stack did not read
     them from `.env`, the new application does, and without them it uses the database of its own compose file. Check
     `private/config.neon` for database settings too;
   - every `COMPOSE_*` line: `COMPOSE_PROJECT_NAME` would override the name in the new compose file, and the new stack
     would take over the containers of the old one.
5. The application reads `.env` as uid 82: `sudo chgrp 82 .env && sudo chmod 640 .env` (or `LAC_RUN_AS=root`).
6. Point `docker-compose.yml` at what the arena has: the same `private`, `upload` and `logs` directories
   (`LAC_*_DIR` in `.env` when they are not under `/home/lac`), its nginx configuration or certificates, and **the same
   console share**. A share with `driver_opts` gets the same options. A share that is a plain volume of the old stack is
   named in `volumes:`, or the new stack starts with an empty one (`docker volume ls` shows the name):

   ```yaml
   lmx:
     external: true
     name: <old project>_lmx
   ```

   Not the old code, `assets` or `dist` volumes, not the mounted `start.sh`, not the git SSH keys.
7. Make sure that the two stacks are two projects, before anything of the new one is started: run
   `docker compose config | grep '^name:'` in the old directory and in the new one. The new one says
   `name: laser-arena`, the old one something else.
8. `docker compose pull`, so that nothing is downloaded on the night.

### The move

No game may be running. In the **old** directory:

1. `docker compose stop web php`. From now on nothing writes to the database.
2. Dump it and check the end of the file, which says `-- Dump completed`:

   ```bash
   docker compose exec -T db sh -c 'exec mysqldump --user=root --password="$MARIADB_ROOT_PASSWORD" \
     --single-transaction --routines --triggers --events lac' >lac.sql
   tail -n 1 lac.sql
   ```

3. Copy the directories the new application will write to: `sudo cp -a /home/lac/uploads /home/lac/uploads.before-move`,
   the same for `private`. If anything failed up to here, `docker compose start` and nothing has changed.
4. `docker compose stop`. **Never `down -v`.**

In the **new** directory:

5. `docker compose up -d --wait db`, then load the dump:

   ```bash
   docker compose exec -T db sh -c 'exec mysql --user=root --password="$MARIADB_ROOT_PASSWORD" lac' </path/to/old/lac.sql
   ```

6. `docker compose up -d`, then `docker compose logs -f php` until `starting RoadRunner`, with no `[lac-start] ERROR`
   before it; `docker compose ps` shows `php` healthy. Do not stop it before that.
7. Open the application, load a game, print one.

### Going back

1. In the new directory: `docker compose stop`.
2. In the old directory: `docker compose start` (not `up`).

The old database, code volume and image are as they were, but the old start fetches from GitHub at every start and moves
to the newest code of its branch: it needs a network (without one it does not start), and it may run newer code than
before the move, which then updates the old database. The commit noted before the move says what ran then.

Games, players and settings saved after the move are in the new database only; the result files of games played since
can be imported again. The new image gave `private`, `upload` and `logs` to `www-data` (uid 82); the old stack runs as
`root` and can read and write them.

Before a second attempt, empty the new database: in the new directory, `docker compose up -d --wait db` and
`docker compose exec -T db sh -c 'exec mysql --user=root --password="$MARIADB_ROOT_PASSWORD" -e "DROP DATABASE lac; CREATE DATABASE lac"'`.

Docker Hub keeps the old images until the last arena has moved; nothing from the new code is pushed there, and `stable`
does not move until then (ADR-0006).
