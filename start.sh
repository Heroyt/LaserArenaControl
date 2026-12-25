#!/bin/sh

set -e

RR_HEALTHCHECK_URL="${RR_HEALTHCHECK_URL:-http://localhost:2114/health}"
RR_HEALTHCHECK_INTERVAL="${RR_HEALTHCHECK_INTERVAL:-5}"
RR_HEALTHCHECK_MAX_FAILURES="${RR_HEALTHCHECK_MAX_FAILURES:-3}"

echo "Entry: $SHELL $0"
echo "Version: $LAC_VERSION"

# Create necessary directories
mkdir -p temp/latte
mkdir -p temp/di
mkdir -p temp/models
mkdir -p temp/cache
mkdir -p logs
mkdir -p upload

ensure_submodules() {
  if [ ! -f ".gitmodules" ]; then
    echo "No .gitmodules file found, skipping submodule initialization"
    return 0
  fi

  if git submodule status --recursive 2>/dev/null | grep -q '^-'; then
    echo "Initializing git submodules..."
  else
    echo "Refreshing git submodules..."
  fi

  git submodule sync --recursive
  git submodule update --init --recursive
}

# Whether this image's PHP and extensions can run the version at a git ref, as its composer.lock asks.
image_runs() {
  check_dir="$(mktemp -d)" || return 0
  check_status=0
  if git show "$1:composer.json" >"$check_dir/composer.json" &&
    git show "$1:composer.lock" >"$check_dir/composer.lock"; then
    check_report="$(composer check-platform-reqs --lock --no-plugins --working-dir="$check_dir" 2>&1)" || {
      check_status=1
      echo "$check_report" | grep -v ' success'
    }
  fi
  rm -rf "$check_dir"
  return "$check_status"
}

# Moves the checkout to origin/<branch>, unless this image cannot run what is there: then the installed version keeps
# running. The image is updated apart from the code (docs/adr/0006-php-8-6.md), and installing code that needs another
# PHP leaves the container restarting for ever.
update_to() {
  # The commit that is checked is the one installed: a pull would fetch again and could bring a newer one.
  target="$(git rev-parse --verify "origin/$1^{commit}")"
  if git rev-parse --quiet --verify HEAD >/dev/null && ! image_runs "$target"; then
    echo "NOT UPDATING: origin/$1 does not run on this image. Keeping the installed version: pull the new image and recreate the container."
    return 0
  fi
  git switch "$1"
  git reset --hard "$target"
}

if [ "$LAC_VERSION" != "dev" ]; then
  if [ -n "$SSH_KEY" ] && [ -f "$SSH_KEY" ]; then
    eval "$(ssh-agent -s)" >/dev/null 2>&1
    if ssh-add "$SSH_KEY"; then
      echo "Setting SSH remote URL for GitHub..."
      git remote set-url origin git@github.com:eSoul-cz/LaserArenaControl.git
      mkdir -p /etc/ssh/ssh_config.d
      echo -e "Host github.com\n    User git\n    Hostname github.com\n    IdentityFile $SSH_KEY\n" > /etc/ssh/ssh_config.d/github.conf
    else
      echo "Failed to add SSH key. Falling back to HTTPS."
      git remote set-url origin https://github.com/eSoul-cz/LaserArenaControl.git
    fi
  else
    echo "No SSH key provided or file does not exist. Using HTTPS remote URL for GitHub."
    git remote set-url origin https://github.com/eSoul-cz/LaserArenaControl.git
  fi
fi

# Update project
echo "Fetching latest changes from GitHub..."
echo "Versions: LAC_VERSION=${LAC_VERSION}, LAC_MODELS_VERSION=${LAC_MODELS_VERSION}"
  if [ "$LAC_VERSION" = "dev" ]; then
    echo "Skipping git fetch for dev"
    ensure_submodules
  else
    git fetch --all --tags
    if [ "$LAC_VERSION" = "stable" ] || [ "$LAC_VERSION" = "staging" ]; then
      update_to "$LAC_VERSION"
      ensure_submodules
    else
      git checkout "v${LAC_VERSION}" -b "stable"
      ensure_submodules
      git -C src/GameModels fetch --all --tags
      git -C src/GameModels checkout "v${LAC_MODELS_VERSION}" -b "stable"
    fi
fi

if [ ! -f "composer.lock" ]; then
  composer update
else
  composer install
fi

composer preload || true
composer dump-autoload

# Function to run asset compilation in background
build_assets() {
  echo "Building assets in background..."
  # Use PNPM or NPM
  if ! command -v pnpm >/dev/null 2>&1; then
    echo "Running with NPM"
    if [ ! -f "package-lock.json" ]; then
      npm update
    else
      npm install
    fi
    npm run build
  else
    echo "Running with PNPM"
    export CI="true"
    if [ ! -f "pnpm-lock.yaml" ]; then
      pnpm update
    else
      # Try pnpm install with frozen lockfile first
      if ! pnpm install; then
        echo "pnpm install failed (likely due to outdated lockfile). Running pnpm update..."
        pnpm update
      fi
    fi
    pnpm run build
  fi
  echo "Asset build completed"
}

run_step() {
  STEP_NAME="$1"
  shift
  STEP_TIMEOUT="$1"
  shift
  echo "Running ${STEP_NAME}..."
  if command -v timeout >/dev/null 2>&1; then
    if timeout "$STEP_TIMEOUT" "$@"; then
      echo "${STEP_NAME} completed"
      return 0
    fi
  else
    if "$@"; then
      echo "${STEP_NAME} completed"
      return 0
    fi
  fi
  echo "${STEP_NAME} failed or timed out, continuing"
  return 1
}

run_console() {
  /usr/local/bin/php -d opcache.enable_cli=0 ./bin/console "$@"
}

# Function to run optional setup tasks in background
run_optional_setup() {
  echo "Running optional setup tasks in background..."

  # These can run after the server is already serving requests
  run_console translations:compile
  run_console regression:update
  run_console theme:generate

  echo "Optional setup tasks completed"
}

# Start asset compilation in background
build_assets &
ASSET_BUILD_PID=$!

# Manually clear temp files
rm -rf ./temp/di/* ./temp/models/* ./temp/cache/* ./temp/latte/* ./temp/*.php ./temp/*.lock || true

# Run critical setup that must complete before server starts
run_step "console install" 300 /usr/local/bin/php -d opcache.enable_cli=0 ./bin/console install

# Clear DI, model and info cache - this is critical for proper operation
run_step "cache clean" 120 /usr/local/bin/php -d opcache.enable_cli=0 ./bin/console cache:clean -dmic

# Compile the route table (temp/routes.php) so the first request does not build it
run_step "routes cache compile" 120 /usr/local/bin/php -d opcache.enable_cli=0 ./bin/console routes:cache:compile

# Cleanup restart.txt if not correctly removed to prevent immediate restart of container
if [ -f ./temp/restart.txt ]; then
  rm -f ./temp/restart.txt
fi

# Start optional setup tasks in background
run_optional_setup &
OPTIONAL_SETUP_PID=$!

# Start the server immediately - don't wait for asset build to complete
echo 'Starting server...'
echo "$PWD"
rr -v
rr serve -c .rr.yaml -p &
RR_PID=$!

echo "Server started"

ASSET_BUILD_STATUS="running"

# Monitor RoadRunner health and restart requests. Docker restart policy only
# applies after this script exits, so we terminate the container ourselves
# when RR is unhealthy or has already died.
HEALTHCHECK_FAILURES=0
while true; do
  if [ "$ASSET_BUILD_STATUS" = "running" ]; then
    if kill -0 $ASSET_BUILD_PID 2>/dev/null; then
      :
    else
      if wait $ASSET_BUILD_PID; then
        echo "Asset build finished"
      else
        echo "Asset build failed"
      fi
      ASSET_BUILD_STATUS="done"
    fi
  fi

  if ! kill -0 $RR_PID 2>/dev/null; then
    echo "RoadRunner process is not running, restarting container..."
    rr stop >/dev/null 2>&1 || true
    exit 1
  fi

  if wget --spider --quiet "$RR_HEALTHCHECK_URL"; then
    HEALTHCHECK_FAILURES=0
  else
    HEALTHCHECK_FAILURES=$((HEALTHCHECK_FAILURES + 1))
    echo "RoadRunner healthcheck failed (${HEALTHCHECK_FAILURES}/${RR_HEALTHCHECK_MAX_FAILURES}): $RR_HEALTHCHECK_URL"
    if [ "$HEALTHCHECK_FAILURES" -ge "$RR_HEALTHCHECK_MAX_FAILURES" ]; then
      echo "RoadRunner healthcheck failed too many times, restarting container..."
      kill $RR_PID 2>/dev/null || true
      kill $OPTIONAL_SETUP_PID 2>/dev/null || true
      rr stop >/dev/null 2>&1 || true
      exit 1
    fi
  fi

  if [ -f ./temp/restart.txt ]; then
    echo "Restarting container..."
    rm -f ./temp/restart.txt

    # Kill background processes
    kill $RR_PID 2>/dev/null || true
    kill $OPTIONAL_SETUP_PID 2>/dev/null || true

    rr stop
    exit 0
  fi
  sleep "$RR_HEALTHCHECK_INTERVAL"
done
