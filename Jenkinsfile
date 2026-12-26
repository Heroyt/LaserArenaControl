@Library(['dockerHelpers', 'testing', 'deploy', 'pipelines']) _

// Checks and release of Laser Arena Control on eSoul's shared `lsrPipeline` (library `pipelines`, see
// `pipelines/vars/lsrPipeline.txt` of the eSoul-cz/jenkins-libraries repository). The multibranch job builds `next` and
// pull requests into `next`. A build of `next` publishes the images; a pull request builds none
// (docker/README.md, "Publishing").
//
// What runs (PHP 8.6, the version of the release image; composer.json needs at least 8.5):
// - `Prepare`: `composer install`, then the application boots (`bin/console list`).
// - `PHP static checks`: PHPStan (`composer phpstan`) and php-cs-fixer (`composer cs`).
// - `PHP Tests`: PHPUnit (`composer test`).
// - `JS static checks`: ESLint, Prettier and vue-tsc of the Vue pages; Stylelint and the Storybook build of the design
//   system (added by the step because package.json has those scripts).
// - `JS tests`: Vitest and the node tests (`pnpm run test`) and the frontend build (`pnpm run build`). Both run PHP
//   (the text catalog of the Vue pages is compiled by PHP), so the node image has both.
// - `Build and push image`, `Smoke test` and `Release tags`, only for a branch with a release rule: the production and web
//   images of both architectures, pushed under a tag of the build alone, then `docker-compose.ci.yml` with them and its
//   checks (`http-smoke`), and only after those the tags of the rule and the Git tags. Never in a pull request.
//
// Left out on purpose, until their findings are cleaned up (a failing check on every pull request is not a signal):
// - `composer validate --strict` (the `version` field and the `@dev` constraints of the module packages, both removed in S2);
// - `composer audit` and `pnpm audit` (advisories in the current locks);
// - type and lint checks of the Latte pages' TypeScript and SCSS (`tsconfig.json`: 800+ type errors).
//
// The submodules (`src/GameModels`, `languages`) are checked out by the job's Git behaviours ("Advanced sub-modules
// behaviours"), not by this file: the pipeline's `checkout scm` does not update them.
lsrPipeline(
    // A public namespace that only Laser Arena Control uses, with a key of its own in the job's store.
    registry: 'rg.fr-par.scw.cloud/laser-arena',
    registryCredentialsId: 'laser-arena-registry',
    // `{version}` is the Git tag on the commit, without one `next-<short commit>`; the application shows it at the foot of every page.
    images: [
        [image: 'laser-arena-control', target: 'production', buildArgs: [LAC_VERSION: '{version}', GIT_COMMIT: '{commit}']],
        [image: 'laser-arena-control-web', target: 'web', buildArgs: [LAC_VERSION: '{version}', GIT_COMMIT: '{commit}']],
    ],
    phpImage: 'php:8.6',
    nodeImage: 'php-node:8.6',
    // The test images are public: no registry login, so no build of a branch or a pull request needs a registry key.
    testRegistryLogin: false,
    // Every Composer package has a public download, the submodules too: no SSH key in the checks.
    composerAuth: [sshCredentials: false],
    // The tests copy `tests/private/config.ini` themselves; the boot check needs the same files and the DI/Latte temp directories.
    prepareCommand: 'mkdir -p temp/di temp/latte && (test -f private/config.ini || cp tests/private/config.ini private/config.ini) && php bin/console list --no-interaction',
    php: [
        composerValidate: false,
        phpstanCommand: 'composer phpstan',
        testCommand: 'composer test',
    ],
    // The defaults run ESLint, format:check, tsc and the build; the tests take no --maxWorkers (two runners in one script).
    node: [
        testCommand: 'pnpm run test',
    ],
    nodeStaticChecks: [],
    composerAudit: false,
    // Images are never built in a pull request.
    testDockerBuild: false,
    smoke: [
        composeFile: 'docker-compose.ci.yml',
        verificationServices: ['http-smoke'],
        changeRequests: false,
        // No public tag moves onto an image before its checks passed.
        holdReleaseTags: true,
        imageVariables: ['laser-arena-control': 'APP_IMAGE', 'laser-arena-control-web': 'WEB_IMAGE'],
    ],
    // Publishing: the images of `next` that passed the smoke test, as `next` and as every Git tag on the commit. The
    // registry is public, and what was public once stays public. `deploy: []` switches it off.
    deploy: [[branches: ['next'], tags: ['next']]],
)
