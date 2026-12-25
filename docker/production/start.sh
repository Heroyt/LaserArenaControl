#!/bin/sh
# Start of the production image (/usr/local/bin/lac-start): the volumes, the database schema and the missing basic data,
# caches, RoadRunner. The application itself is in the image: nothing is downloaded or built here.
set -eu

cd /var/www
RUN_AS="${LAC_RUN_AS:-www-data}"
HEALTH_URL="${RR_HEALTHCHECK_URL:-http://localhost:2114/health}"
HEALTH_INTERVAL="${RR_HEALTHCHECK_INTERVAL:-5}"
HEALTH_MAX_FAILURES="${RR_HEALTHCHECK_MAX_FAILURES:-3}"
WRITABLE="temp logs upload private"
# The folders shared with the console's computer. It may be off or unreachable when LAC starts, so nothing here waits for
# them long or needs them: games can also come through the agent, and the share is used again once it is back.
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
    # A network share keeps its own owner and refuses.
    timeout "$SHARE_WAIT" find "$dir" ! -user "$RUN_AS" -exec chown "$RUN_AS:$group" {} + 2>/dev/null || true
  done
  for dir in $WRITABLE; do
    # A mounted directory may refuse a new owner; the check below decides whether that is enough.
    find "$dir" ! -user "$RUN_AS" -exec chown "$RUN_AS:$group" {} + 2>/dev/null || true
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
step() {
  name="$1"
  limit="$2"
  shift 2
  log "$name"
  timeout "$limit" php -d opcache.enable_cli=0 bin/console "$@" || log "ERROR: '$*' failed; the application starts anyway. Read the output above."
}

php -d opcache.enable_cli=0 docker/production/database-ready.php "${LAC_DB_WAIT:-120}"
step "database schema and missing basic data" 600 install
step "caches" 120 cache:clean -dmic
step "routes" 120 routes:cache:compile
step "theme of this arena" 60 theme:generate

# Coefficients computed from the stored games; the server does not wait for them.
(console regression:update >/dev/null || log "ERROR: regression:update failed") &

log "starting RoadRunner"
rr serve -c .rr.yaml &
RR_PID=$!

stopping=0
stop_server() {
  stopping=1
  kill -TERM "$RR_PID" 2>/dev/null || true
}
trap stop_server TERM INT

failures=0
while kill -0 "$RR_PID" 2>/dev/null; do
  sleep "$HEALTH_INTERVAL" &
  wait $! || true
  if [ "$stopping" = 1 ]; then
    break
  fi

  # The restart button of the application: end the container, Docker starts it again (restart: unless-stopped).
  if [ -f temp/restart.txt ]; then
    log "restart requested"
    stop_server
    break
  fi

  if wget -q -O /dev/null "$HEALTH_URL"; then
    failures=0
  else
    failures=$((failures + 1))
    log "RoadRunner health check failed ($failures/$HEALTH_MAX_FAILURES)"
    if [ "$failures" -ge "$HEALTH_MAX_FAILURES" ]; then
      log "ERROR: RoadRunner does not answer: ending the container"
      kill -TERM "$RR_PID" 2>/dev/null || true
      wait "$RR_PID" || true
      exit 1
    fi
  fi
done

status=0
# A signal interrupts wait: go on waiting until RoadRunner has finished its requests and jobs.
while kill -0 "$RR_PID" 2>/dev/null; do
  wait "$RR_PID" || true
done
wait "$RR_PID" || status=$?
if [ "$stopping" = 1 ]; then
  log "stopped"
  exit 0
fi
log "ERROR: RoadRunner ended with status $status"
exit 1
