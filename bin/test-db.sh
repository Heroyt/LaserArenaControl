#!/usr/bin/env bash
#
# The tests that need a database: throwaway MariaDB and Redis containers on free ports, an installed schema and
# PHPUnit (tests/Integration unless the arguments name other tests), then the recorded pages once more with the switch
# to the unified game tables on.
#
#   composer test:db
#   composer test:db -- --filter LigaApiTest
#
# The tests run on a temporary copy of the checkout, with its uncommitted changes. Nothing in the checkout is written
# (private/config.neon, temp/, logs/, upload/ stay as they are), so several runs do not disturb each other, and an
# interrupted run leaves nothing behind. Needs Docker, git, PHP with the extensions of composer.json, the submodules,
# the Composer dependencies (`composer install`) and the built frontend (`pnpm build`).

set -euo pipefail

cd "$(dirname "$0")/.."
root=$PWD
php=${PHP_BINARY:-php}
name=lac-test-db-$$
copy=

fail() {
	echo "test-db: $*" >&2
	exit 1
}

cleanup() {
	# A second Ctrl+C must not stop the removal
	trap '' INT TERM HUP
	docker rm --force --volumes "$name-mariadb" "$name-redis" >/dev/null 2>&1 || true
	if [[ -n $copy ]]; then
		rm -rf "$copy"
	fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

# wait_for <what> <command...>: until the command succeeds, at most two minutes
wait_for() {
	local what=$1
	shift
	for _ in {1..120}; do
		if "$@" >/dev/null 2>&1; then
			return
		fi
		sleep 1
	done
	fail "$what did not start in two minutes"
}

# published_port <container> <port>: the free port of this machine Docker chose for it
published_port() {
	local address
	address=$(docker port "$1" "$2/tcp")
	echo "${address##*:}"
}

docker info >/dev/null 2>&1 || fail "Docker is not running"
[[ -f vendor/autoload.php ]] || fail "vendor/ is missing, run composer install"
[[ -d src/GameModels/Game && -d languages/cs_CZ ]] || fail "the submodules are missing, run git submodule update --init"
[[ -f dist/vite/.vite/manifest.json ]] || fail "the built frontend is missing, run pnpm install && pnpm build"

# Tracked and new files (not the ignored ones), plus the ignored directories the application needs
copy=$(mktemp -d "${TMPDIR:-/tmp}/lac-test-db.XXXXXX")
{
	git ls-files -z --cached --others --exclude-standard
	printf 'vendor\0dist\0'
} | while IFS= read -r -d '' path; do
	# A deleted file is still listed until the deletion is staged
	if [[ -e $path || -L $path ]]; then
		printf '%s\0' "$path"
	fi
done | tar --null -T - -cf - | tar -xf - -C "$copy"

docker run --detach --name "$name-mariadb" --publish 127.0.0.1::3306 \
	--env MARIADB_ROOT_PASSWORD=root --env MARIADB_DATABASE=lac_test mariadb:10.6 >/dev/null
docker run --detach --name "$name-redis" --publish 127.0.0.1::6379 redis:7.4-alpine >/dev/null
db_port=$(published_port "$name-mariadb" 3306)
redis_port=$(published_port "$name-redis" 6379)
# Over TCP: the server that initialises the data directory listens on its socket only
wait_for MariaDB docker exec "$name-mariadb" mysql -h127.0.0.1 -uroot -proot -e 'SELECT 1' lac_test
wait_for Redis docker exec "$name-redis" redis-cli ping

cd "$copy"
mkdir -p private logs temp/di temp/latte upload
cp tests/private/config.ini private/config.ini

export DB_HOST=127.0.0.1 DB_PORT="$db_port" DB_NAME=lac_test DB_USER=root DB_PASSWORD=root
export REDIS_HOST=127.0.0.1 REDIS_PORT="$redis_port"
export LAC_TEST_DB=1 LIGA_API_URL=http://127.0.0.1:9/
# Game settings of the shell would change the game codes and times the tests expect, and the switch of the shell the
# run that is to be without it
unset GAME_PREFIX GAME_LOADED_TIME GAME_RESULTS_TIME GAME_STARTED_TIME LAC_UNIFIED_GAMES LAC_TEST_UNIFIED

install() {
	if ! "$php" bin/console install >logs/test-db-install.log 2>&1; then
		tail -n 40 logs/test-db-install.log >&2
		fail "the database installation failed"
	fi
}
install

# Arguments that name tests replace the default directory; absolute paths must point into the copy
arguments=()
tests=tests/Integration
for argument in "$@"; do
	argument=${argument#"$root"/}
	argument=${argument#./}
	if [[ $argument == tests/* || $argument == src/* ]]; then
		tests=
	fi
	arguments+=("$argument")
done

status=0
"$php" -d memory_limit=2G vendor/bin/phpunit ${arguments[@]+"${arguments[@]}"} ${tests:+"$tests"} || status=$?

# The second run of the recorded pages: with the switch to the unified game tables on (tests/Support/Pages)
if [[ ${UPDATE_PAGE_GOLDEN:-} != 1 ]]; then
	echo "test-db: the recorded pages with LAC_UNIFIED_GAMES on"
	# As the first run found it: some page tests need tables no earlier test has filled
	docker exec "$name-mariadb" mysql -h127.0.0.1 -uroot -proot -e 'DROP DATABASE lac_test; CREATE DATABASE lac_test'
	docker exec "$name-redis" redis-cli flushall >/dev/null
	install
	LAC_TEST_UNIFIED=1 "$php" -d memory_limit=2G vendor/bin/phpunit ${arguments[@]+"${arguments[@]}"} ${tests:+"$tests"} --group golden --do-not-fail-on-empty-test-suite || status=$?
fi

# The recorded pages are the one thing a run is meant to change
if [[ ${UPDATE_PAGE_GOLDEN:-} == 1 ]]; then
	cp -R tests/Golden/pages/. "$root/tests/Golden/pages/"
fi

exit "$status"
