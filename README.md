# Laser arena control

[![PHP Unit test](https://github.com/Heroyt/LaserArenaControl/actions/workflows/php_test.yml/badge.svg)](https://github.com/Heroyt/LaserArenaControl/actions/workflows/php_test.yml)

Vojík Tomáš <xvojik00@stud.vutbr.cz>, <vojik@wboy.cz>

## Branches

| Branch | Role | Takes |
|---|---|---|
| `stable` | Production line. Arenas with `LAC_VERSION=stable` pull it at container start (`start.sh`) | Hotfixes and security fixes only |
| `staging` | Pre-release line of the current stack (`LAC_VERSION=staging`) | Fixes that are tried before `stable` |
| `next` | Integration branch of the přestavba programme (PHP 8.6, new LSR, game rework, the new deploy). It becomes the main branch after the release; releases are then tagged on it | All programme work, by pull request |
| `master` | Unused: nothing builds or deploys from it. To be removed | — |

- A hotfix goes to `stable` and is merged forward into `staging` and `next`.
- `stable` and `staging` are merged forward into `next` every week, so `next` never falls behind production.
- Programme work never goes to `stable` or `staging`; nothing from `next` reaches an arena before the release.

## Installation

First, you need to set up the app's config file.

Copy the `/private/config_dummy.ini` file to `/private/config.ini` and change the necessary DB connection configuration.

Then, install the application by calling:

```shell
$ composer install-app
```

This will install all dependencies, build webpack assets (css and js), create all DB tables and seed it with starting
data.

Lastly, you can start the PHP server with:

```shell
$ composer serve
```

*(You don't have to start the server if you have Apache setup already)*

## Useful commands

```shell
$ composer build
```

Installs composer dependencies, installs npm dependencies, builds webpack assets.

```shell
$ composer build-production
```

Installs composer dependencies, installs npm dependencies, builds webpack assets and removes dev-dependencies.

```shell
$ composer install-app
```

Runs `composer build` and installs database - creating DB tables and seeding some data.

```shell
$ composer test
```

Runs unit tests.

```shell
$ composer serve
```

Starts PHP server on port `8000`.

```shell
$ composer docs
```

Generates doxygen API docs.

```shell
$ npm run build
```

Builds webpack assets in production mode.

```shell
$ npm run build-dev
```

Builds webpack assets in development mode.

```shell
$ npm run watch
```

Builds webpack assets. Watches assets changes and auto-builds on save.
