#!/bin/sh
# Builds the production and web images for the architecture of this machine, reads every layer for secrets and runs the
# smoke test; removes the images again. Pushes nothing. Run from the repository root (Jenkins and a developer alike).
#
#   docker/ci-image.sh [options of docker build, such as --secret id=composer_auth,env=COMPOSER_AUTH]
set -eu

# Unique per build on a Docker daemon that other builds share.
tag="ci-$(echo "${BUILD_TAG:-$$}" | cksum | cut -d" " -f1)-$(uname -m)"
app="laser-arena-control:$tag"
web="laser-arena-control-web:$tag"
revision="$(git rev-parse HEAD)"

trap 'docker image rm "$app" "$web" >/dev/null 2>&1 || true' EXIT

for target in "production $app" "web $web"; do
  docker build --pull --file docker/Dockerfile --target "${target% *}" \
    --build-arg "LAC_VERSION=0.0.0-$tag" --build-arg "GIT_COMMIT=$revision" \
    "$@" --tag "${target#* }" .
done

python3 docker/check-image.py "$app" "$web"
# The check itself: planted secrets must be found.
python3 docker/check-image.py --self-test "$web"
sh docker/smoke-test.sh "$app" "$web"
