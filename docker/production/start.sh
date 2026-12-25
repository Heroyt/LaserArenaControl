#!/bin/sh
# Start of the production image (/usr/local/bin/lac-start): the volumes, the database schema and the missing basic data,
# caches, RoadRunner. The application itself is in the image: nothing is downloaded or built here.
set -eu

cd /var/www
RUN_AS="${LAC_RUN_AS:-www-data}"
HEALTH_URL="${RR_HEALTHCHECK_URL:-http://localhost:2114/health}"
HEALTH_INTERVAL="${RR_HEALTHCHECK_INTERVAL:-5}"
HEALTH_MAX_FAILURES="${RR_HEALTHCHECK_MAX_FAILURES:-3}"
# A health check without an answer counts as failed after this long.
HEALTH_TIMEOUT=5
# How long RoadRunner gets after a TERM before it is killed. It may take up to 30 s by itself, also with no job running,
# and the compose files give the container 40 s (stop_grace_period).
STOP_WAIT=35
WRITABLE="temp logs upload private"
# The folders shared with the console's computer. It may be off or unreachable when LAC starts, so nothing here waits for
# them long or needs them: games can also come through the agent, and the share is used again once it is back. A share that
# Docker mounts itself is out of its reach: without it the container does not start (docker/README.md).
SHARES="lmx lmx6"
SHARE_WAIT=15

log() { echo "[lac-start] $*"; }

# Asks the system, not the mode of the directory as the shell's `test -w` does: that one calls a read-only mount writable.
WRITABLE_CHECK='exit(is_writable($argv[1]) ? 0 : 1);'

# The folders the console and LAC exchange files in are made as an installation has had them.
mkdir -p temp/latte temp/di temp/models temp/cache logs/tracy upload private 2>/dev/null || true
timeout "$SHARE_WAIT" mkdir -p lmx/results lmx/games lmx6 2>/dev/null || true

# Volumes come with the owner of whoever filled them (an older installation ran as root): give them to the user the
# application runs as, then go on as that user.
if [ "$(id -u)" = 0 ] && [ "$RUN_AS" != root ]; then
  group="$(id -gn "$RUN_AS")"
  for dir in $SHARES; do
    # Only what root owns, as an older installation left it, and only the owner: whoever else writes to the share
    # (Samba) keeps the access. A network share keeps its own owner and refuses.
    timeout "$SHARE_WAIT" find "$dir" -user root -exec chown -h "$RUN_AS" {} + 2>/dev/null || true
  done
  for dir in $WRITABLE; do
    # A mounted directory may refuse a new owner; the check below decides whether that is enough.
    # -h: a link changes its own owner, never the file it points to.
    find "$dir" ! -user "$RUN_AS" -exec chown -h "$RUN_AS:$group" {} + 2>/dev/null || true
    if ! su-exec "$RUN_AS" php -n -r "$WRITABLE_CHECK" "$dir"; then
      log "ERROR: $dir is not writable by $RUN_AS. Change the owner or mode of the mounted directory, or set LAC_RUN_AS=root."
      exit 1
    fi
  done
  exec su-exec "$RUN_AS" "$0" "$@"
fi

if [ -f .env ] && [ ! -r .env ]; then
  log "ERROR: .env is not readable by $(id -un). Allow reading it (chmod), or set LAC_RUN_AS=root."
  exit 1
fi

log "Laser Arena Control $(cat build.json), running as $(id -un)"
trap 'exit 143' TERM INT

for dir in $SHARES; do
  if ! timeout "$SHARE_WAIT" php -n -r "$WRITABLE_CHECK" "$dir"; then
    log "WARNING: $dir is not writable by $(id -un) or does not answer. LAC starts without it: files cannot be exchanged with the console there until it is."
  fi
done

# Left by the restart button or by the previous start of this container.
rm -rf temp/restart.txt temp/di/* temp/models/* temp/cache/* temp/latte/* temp/*.php temp/*.lock

if [ ! -f private/config.ini ]; then
  log "private/config.ini is missing: writing the default one"
  cp docker/production/config.ini private/config.ini
fi

console() { php -d opcache.enable_cli=0 bin/console "$@"; }

# A failure is loud and does not stop the start: an arena with an old schema still shows what it can, and whoever
# watches the start reads it (fix forward or go back).
# A step runs in the foreground, so a TERM waits for it (a change of the schema is not cut in half) and the start ends
# before the next one. A step longer than the stop_grace_period is killed with the container (docker/README.md).
step() {
  name="$1"
  limit="$2"
  shift 2
  log "$name"
  timeout "$limit" php -d opcache.enable_cli=0 bin/console "$@" || log "ERROR: '$*' failed; the application starts anyway. Read the output above."
}

# Without a database there is nothing to start: it ends the container, and Docker starts it again. Waiting only reads, so
# a TERM ends it at once.
php -d opcache.enable_cli=0 docker/production/database-ready.php "${LAC_DB_WAIT:-120}" &
wait $!
step "database schema and missing basic data" 600 install
step "caches" 120 cache:clean -dmic
step "routes" 120 routes:cache:compile
step "theme of this arena" 60 theme:generate

# Coefficients computed from the stored games; the server does not wait for them.
(console regression:update >/dev/null || log "ERROR: regression:update failed") &

log "starting RoadRunner"
rr serve -c .rr.yaml &
RR_PID=$!

# One TERM only: RoadRunner takes a second one as the order to quit without finishing its jobs.
termed=0
term_server() {
  [ "$termed" = 1 ] && return
  termed=1
  kill -TERM "$RR_PID" 2>/dev/null || true
}

# Ends RoadRunner: it may finish its requests and jobs; one that does not end is killed.
end_server() {
  term_server
  waited=0
  while kill -0 "$RR_PID" 2>/dev/null && [ "$waited" -lt "$STOP_WAIT" ]; do
    sleep 1 &
    wait $! || true
    waited=$((waited + 1))
  done
  if kill -0 "$RR_PID" 2>/dev/null; then
    log "ERROR: RoadRunner did not end within $STOP_WAIT s: killing it"
    kill -KILL "$RR_PID" 2>/dev/null || true
  fi
}

stopping=0
trap 'stopping=1; term_server' TERM INT

failures=0
while kill -0 "$RR_PID" 2>/dev/null; do
  sleep "$HEALTH_INTERVAL" &
  wait $! || true
  [ "$stopping" = 0 ] || break

  # The restart button of the application: end the container, Docker starts it again (restart: unless-stopped).
  if [ -f temp/restart.txt ]; then
    log "restart requested"
    stopping=1
    break
  fi

  # With a time limit and in the background: a server that accepts and never answers must neither pass as healthy nor
  # keep a TERM waiting.
  timeout "$HEALTH_TIMEOUT" wget -q -O /dev/null "$HEALTH_URL" &
  check=0
  # The shell's own notice of a check ended by the time limit is left out; the failure is logged below.
  wait $! 2>/dev/null || check=$?
  [ "$stopping" = 0 ] || break
  if [ "$check" = 0 ]; then
    failures=0
    continue
  fi
  failures=$((failures + 1))
  log "RoadRunner health check failed ($failures/$HEALTH_MAX_FAILURES)"
  if [ "$failures" -ge "$HEALTH_MAX_FAILURES" ]; then
    log "ERROR: RoadRunner does not answer: ending the container"
    end_server
    exit 1
  fi
done

if [ "$stopping" = 1 ]; then
  end_server
  log "stopped"
  exit 0
fi
status=0
wait "$RR_PID" || status=$?
log "ERROR: RoadRunner ended with status $status"
exit 1
