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
A failed installation step is logged as `[lac-start] ERROR` and the application starts anyway: read the log after every
update.

## The running version and updates

The version is shown at the foot of every page and lies in `build.json`. There is no update from inside the application:
an update is a new image.

1. Note the current `LAC_IMAGE` and `LAC_WEB_IMAGE` lines of `.env`; back up the database and `upload/`.
2. Set both to the new release, `name:version@sha256:digest` (the release job prints them).
3. `docker compose pull && docker compose up -d`, then read `docker compose logs php` and open the application.

Back: put the noted lines back and `up -d`. A release that changed the database may need the backup too: the schema only
moves forward.

The restart button of the application restarts the container, nothing else.

## Trying the images locally

```bash
sh docker/ci-image.sh             # builds both, reads every layer for secrets, smoke test, removes them

docker build --target production -t lac:local -f docker/Dockerfile .
docker build --target web -t lac-web:local -f docker/Dockerfile .
python3 docker/check-image.py lac:local lac-web:local
sh docker/smoke-test.sh lac:local lac-web:local                      # empty database
sh docker/smoke-test.sh lac:local lac-web:local path/to/copy.sql.gz  # a copy of a real database, never published
APP_IMAGE=lac:local WEB_IMAGE=lac-web:local docker compose -f docker-compose.ci.yml up -d --wait
```

`composer install` in the build is anonymous; a GitHub token may be passed as a BuildKit secret
(`--secret id=composer_auth,env=COMPOSER_AUTH`), never as a build argument.

## Publishing

`ci/release.Jenkinsfile` publishes; it is **switched off** (`enabled: false`) until the registry exists. Its settings
(registry, namespaces, image names, credential id) are at its top and nowhere else. It builds both architectures into a
private staging namespace, scans the pushed digest for secrets in every layer and for critical weaknesses with a fix,
reads every layer for files that never belong there, runs the smoke test and copies the same digest into the public
namespace (`dockerPromoteImages` of jenkins-libraries), which refuses a version that holds anything else. `stable` is
moved by a separate run (`dockerMoveReleaseTag`). Every login with the publishing key is private to the build.

An urgent release with a known weakness names it in `.trivyignore.yaml`, each entry with a `statement` and an
`expired_at` date. A secret is never excepted.

For the first release, note in its release notes: it is not yet proven that the registry answers "not found" for a
repository that does not exist yet, which the publication relies on; if it answers otherwise, the run stops before
anything is public.

The repository is public, and a pull request of one of its branches runs its own `Jenkinsfile`. Code cannot keep a
credential from it; Jenkins has to:

- the publishing credential (Secret text `laser-arena-registry`) lies only in the store of the folder
  `LaserArena` (every job in that folder can use it, so only the release job goes in), never globally and never at
  the checks job;
- the release job is a Pipeline, the only job of that folder, started by hand, reading `ci/release.Jenkinsfile` from `next`; it builds
  no pull request and no other branch;
- the checks job `LaserArenaControl` holds its own read-only `scaleway_secret_key`;
- neither job discovers pull requests from forks;
- `next` is protected by a ruleset (a change needs a reviewed pull request);
- the node of the release job has Docker Buildx, Python 3 and Trivy.

## Moving an arena from the old layout (`heroyt/laser-arena-control`)

The old stack keeps the application in a volume over `/var/www` and fetches code at every start. The new one is **a new
compose project beside it** (`docker-compose.arena.yml`): image and code arrive together, and the old stack stays
untouched for going back. Do not move the old stack in place, and do not switch a running installation to the new image
with its old volumes.

Before the night of the move:

1. In the old code volume, look for files that exist only there: `git status --ignored` in `/var/www` (local edits,
   result files under `lmx/`, anything a person added). Copy what matters.
2. Write the new `.env`: the old one plus `DB_PASSWORD` (the password of the database, which the old application never
   read: it used `laser-arena-control`), the Mercure keys and the two image lines. Any `DB_*` line that is already there
   is read now: check it.

The move:

1. Back up the database (`mysqldump`) and `upload/`; check that the dump ends with `Dump completed`.
2. Stop the old stack: `docker compose stop`. **Never `down -v`.**
3. Start only `db` of the new stack and load the dump into it. The old database volume stays as it was.
4. Point the new stack at the same `private`, `upload` and `logs` directories, the same console share and, if the arena
   has one, the same nginx configuration or certificates. Not the old code, `assets` or `dist` volumes, not the mounted
   `start.sh`, not the git SSH keys.
5. `docker compose up -d`; read `docker compose logs php`, open the application, load a game, print one.

Going back: `docker compose stop` in the new stack, `docker compose start` in the old one. Its code, database and images
are as they were. Games played after the move are in the new database only; their result files can be imported again.
The new image changed the owner of `private`, `upload` and `logs` to `www-data` (uid 82), which the old stack, running as
root, can read and write.

Docker Hub keeps the old images until the last arena has moved; nothing from the new code is pushed there, and `stable`
does not move until then (ADR-0006).
