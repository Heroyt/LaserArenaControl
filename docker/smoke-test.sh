#!/bin/sh
# Smoke test of the production images with their services (docker-compose.ci.yml).
#
#   docker/smoke-test.sh APP_IMAGE WEB_IMAGE                       # an empty database
#   docker/smoke-test.sh APP_IMAGE WEB_IMAGE copy-of-arena.sql.gz  # a copy of a real database
#   docker/smoke-test.sh --down    # removes the stack an interrupted run of this build left behind (BUILD_TAG)
#
# Checks: first start, /health, a Latte page, the files of the Vue entry, the import of result files, a print through
# Gotenberg, a second start that changes nothing in the database, a stop and a power cut in the middle of the import,
# the restart button, and a start without the console share. A copy of real data runs without a route to the outside, and only table names and counts of
# it are ever printed. Run from the repository root.
set -eu

# Of this build and architecture, so that what an interrupted run left can be found again.
PROJECT="lac-smoke-$(echo "${BUILD_TAG:-$$}" | cksum | cut -d" " -f1)-$(uname -m)"
dc() { docker compose -p "$PROJECT" -f docker-compose.ci.yml "$@"; }
remove_stack() { dc down --timeout 0 --volumes --remove-orphans >/dev/null 2>&1; }

if [ "${1:-}" = --down ]; then
  # The compose file asks for the images, `down` does not use them.
  export APP_IMAGE=none WEB_IMAGE=none
  remove_stack
  exit
fi
[ $# -ge 2 ] || { sed -n '2,12p' "$0"; exit 2; }
APP_IMAGE="$1"
WEB_IMAGE="$2"
DUMP="${3:-}"
export APP_IMAGE WEB_IMAGE
[ -z "$DUMP" ] || export LAC_CI_INTERNAL=true

WORK="$(mktemp -d)"
VERSION="$(docker image inspect -f '{{index .Config.Labels "org.opencontainers.image.version"}}' "$APP_IMAGE")"
GOLDEN="tests/Golden/games"

say() { echo "== $*"; }
fail() { echo "FAIL: $*" >&2; exit 1; }

# An aborted Jenkins step sends TERM to one process after the other and KILL a few seconds later: once the cleaning up
# has started, no further signal stops it.
cleanup() {
  status=$?
  trap '' INT TERM
  trap - EXIT
  if [ "$status" != 0 ]; then
    echo "--- logs of the failed run (last lines)"
    # A copy of real data: its logs may hold names, so none are printed.
    if [ -z "$DUMP" ]; then dc logs --no-color --tail 80 php web || true; fi
  fi
  remove_stack || true
  rm -rf "$WORK"
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

sql() { dc exec -T db mysql --user=root --password=lac-ci --batch --skip-column-names lac -e "$1"; }
# Page of the web container; wget fails on a status that is not 2xx.
page() { dc exec -T web wget -q -O - "http://127.0.0.1$1"; }

# One line per base table: name, checksum of its content, number of rows. A query that fails ends the test: two empty
# snapshots would compare as equal.
snapshot() {
  sql "SELECT table_name FROM information_schema.tables WHERE table_schema = 'lac' AND table_type = 'BASE TABLE' ORDER BY table_name" >"$WORK/tables" ||
    fail "the tables cannot be listed"
  [ -s "$WORK/tables" ] || fail "the database has no table"
  while read -r table; do
    checksum="$(sql "CHECKSUM TABLE \`$table\`" </dev/null)" && rows="$(sql "SELECT COUNT(*) FROM \`$table\`" </dev/null)" ||
      fail "the table $table cannot be read"
    printf '%s %s %s\n' "$table" "$(echo "$checksum" | cut -f2)" "$rows"
  done <"$WORK/tables" >"$1"
}

# Names of the tables that differ between two snapshots, with the row counts.
changed() {
  awk 'NR == FNR { sum[$1] = $2; rows[$1] = $3; next }
       !($1 in sum) { print "  new table " $1 " (" $3 " rows)"; next }
       sum[$1] != $2 { print "  " $1 ": " rows[$1] " -> " $3 " rows" }
       { delete sum[$1] }
       END { for (table in sum) print "  table gone: " table }' "$1" "$2"
}

# Errors of the start and fatal errors of PHP since the containers were created end the test.
check_start_errors() { # $1 = the start's name
  dc logs --no-color php >"$WORK/php.log" 2>&1 || fail "the log of the application cannot be read"
  grep -qF '[lac-start]' "$WORK/php.log" || fail "the log of the application holds nothing of its start"
  if grep -E '\[lac-start\] ERROR|PHP Fatal|Fatal error' "$WORK/php.log" >"$WORK/errors"; then
    # A copy of real data: nothing of its log is printed.
    [ -n "$DUMP" ] || cat "$WORK/errors"
    fail "$1 logged an error"
  fi
}

start_stack() { # $1 = the start's name, then further arguments of `up`
  name="$1"
  shift
  begin=$(date +%s)
  dc up -d --wait --wait-timeout 900 "$@" >"$WORK/up.log" 2>&1 || { tail -20 "$WORK/up.log"; fail "$name did not become healthy"; }
  echo "   healthy after $(($(date +%s) - begin)) s"
  check_start_errors "$name"
}

# Result files of the repository that import cleanly (its broken and empty ones are left out).
results() { ls "$GOLDEN"/evo5-*.game | grep -v -e _error -e payload; }

imported() { sql "SELECT COUNT(*) FROM result_file_imports WHERE status = 'imported' AND path LIKE '%/smoke-%'"; }
games() { sql "SELECT COUNT(*) FROM evo5_games"; }
# The games that the imported result files of this test led to, each counted once.
imported_games() {
  sql "SELECT COUNT(DISTINCT g.code) FROM result_file_imports i JOIN evo5_games g ON g.code = i.last_game_code WHERE i.status = 'imported' AND i.path LIKE '%/smoke-%'"
}

wait_for_imports() { # $1 = expected number of result files
  end=$(($(date +%s) + 240))
  while :; do
    count="$(imported)" || fail "the imports cannot be read from the database"
    # Only a number that is high enough ends the wait, never an answer that is no number.
    [ "$count" -ge "$1" ] && break
    if [ "$(date +%s)" -ge "$end" ]; then
      sql "SELECT SUBSTRING_INDEX(path, '/', -1), status FROM result_file_imports WHERE path LIKE '%/smoke-%' AND status <> 'imported'"
      fail "only $count of $1 result files were imported within 240 s"
    fi
    sleep 3
  done
}

copy_results() { # $1 = first, $2 = last file of results()
  results | sed -n "$1,$2p" | while read -r file; do
    dc cp "$file" "php:/var/www/lmx/results/smoke-$(basename "$file")" >/dev/null 2>&1 </dev/null
  done
}

if [ -n "$DUMP" ]; then
  say "loading the copy of a real database"
  # The pipe below would hide that gzip stopped at a cut off end.
  gzip -t "$DUMP" || fail "the copy of the database is not a whole gzip file"
  dc up -d --wait db >"$WORK/up.log" 2>&1
  gzip -dc "$DUMP" | dc exec -T db mysql --user=root --password=lac-ci lac
  snapshot "$WORK/loaded"
  echo "   $(wc -l <"$WORK/loaded" | tr -d ' ') tables"
fi

say "first start"
start_stack "the first start"
[ "$(dc exec -T php ps -o user,comm | awk '$2 == "rr" { print $1; exit }')" = www-data ] || fail "RoadRunner does not run as www-data"
if [ -n "$DUMP" ]; then
  snapshot "$WORK/migrated"
  echo "   tables the first start changed:"
  changed "$WORK/loaded" "$WORK/migrated"
fi

say "pages"
page /health >/dev/null || fail "/health"
page / >"$WORK/new-game.html" || fail "the Latte page /"
grep -qF "Laser Arena Control $VERSION" "$WORK/new-game.html" || fail "the page does not show the version $VERSION"
page /settings >/dev/null || fail "/settings"
entry="$(dc exec -T php php -r 'echo json_decode(file_get_contents("dist/vite/.vite/manifest.json"), true)["assets/js/app.ts"]["file"];')"
[ -n "$entry" ] || fail "the Vite manifest names no file of the application"
for path in "/dist/vite/$entry" /dist/main.js /dist/main.css /dist/theme.css /assets/images/logo.svg; do
  page "$path" >/dev/null || fail "$path"
done

say "import of a result file and print"
games_before="$(games)"
copy_results 1 1
wait_for_imports 1
code="$(sql "SELECT code FROM evo5_games ORDER BY id_game DESC LIMIT 1")"
style="$(sql "SELECT id_style FROM print_styles ORDER BY id_style LIMIT 1")"
# The address the results page prints with: language, copies, style, template.
[ "$(page "/results/$code/print/cs_CZ/1/$style/graphical" | head -c 4)" = "%PDF" ] || fail "the print of game $code is not a PDF"

say "second start: the database must stay as it is"
# What an arena sets and the start must keep.
dc exec -T -u www-data php php <<'PHP'
<?php
const ROOT = '/var/www/';
require ROOT . 'include/load.php';
App\Core\Info::set('default_print_template', 'erwins-choice');
PHP
sql "UPDATE gate_screens SET \`order\` = 42 ORDER BY id_screen LIMIT 1"
dc stop php >/dev/null 2>&1
snapshot "$WORK/before"
start_stack "the second start" --force-recreate php
# Long enough for every job of the scheduler that runs within a minute.
sleep 65
dc stop php >/dev/null 2>&1
snapshot "$WORK/after"
difference="$(changed "$WORK/before" "$WORK/after")"
[ -z "$difference" ] || fail "the second start changed the database:
$difference"
[ "$(sql "SELECT COUNT(*) FROM gate_screens WHERE \`order\` = 42")" -ge 1 ] || fail "the changed gate screen was reset"
check_start_errors "the second start"
start_stack "the start after the comparison"

say "stop and power cut in the middle of the import"
copy_results 2 7
sleep 4
dc restart -t 40 php >/dev/null 2>&1
start_stack "the start after a stop"
copy_results 8 13
sleep 4
dc kill php >/dev/null 2>&1
start_stack "the start after a power cut"
wait_for_imports 13
# One game for every result file, none lost and no two in one. A copy of real data may hold some of them already, so the
# games are found through the imports; the table growing by more would be a game stored a second time.
stored="$(imported_games)"
[ "$stored" = 13 ] || fail "13 result files are stored as $stored games"
games_after="$(games)"
[ "$((games_after - games_before))" -le 13 ] || fail "13 result files added $((games_after - games_before)) games"
page /health >/dev/null || fail "/health after the restarts"

say "restart button"
# The container is named before the restart: a list of the running ones would not hold one that stayed down.
container="$(dc ps -q php)"
[ -n "$container" ] || fail "the application is not running"
started="$(docker inspect -f '{{.State.StartedAt}}' "$container")"
page /system/restart >/dev/null
end=$(($(date +%s) + 120))
while :; do
  state="$(docker inspect -f '{{.State.Running}} {{.State.StartedAt}}' "$container")" || fail "the state of the application cannot be read"
  case "$state" in
    "true $started") ;;
    "true "*) break ;;
  esac
  [ "$(date +%s)" -lt "$end" ] || fail "the container did not restart (running: ${state%% *})"
  sleep 3
done
start_stack "the start after the restart button"

say "start without the console share"
LAC_CI_SHARE_MODE=ro
export LAC_CI_SHARE_MODE
start_stack "the start without the console share"
dc logs --no-color --since 5m php | grep -q 'WARNING: lmx is not writable' || fail "the start did not report the unusable share"
page /health >/dev/null || fail "/health without the console share"

say "PASSED (version $VERSION)"
