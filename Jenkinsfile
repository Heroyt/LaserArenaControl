@Library(['dockerHelpers', 'testing', 'deploy', 'pipelines']) _

// Checks of Laser Arena Control on eSoul's shared `lsrPipeline` (library `pipelines`, see `pipelines/vars/lsrPipeline.txt` of the
// eSoul-cz/jenkins-libraries repository). The multibranch job builds `next` and pull requests into `next` and deploys nothing:
// there is no `deploy` rule, so no release image is built and no Komodo credential is used. Release and deploy come with S3.
//
// What runs (PHP 8.4 test image: the `orisai/*` packages of `composer.lock` do not install on PHP 8.5):
// - `Prepare`: `composer install`, then the application boots (`bin/console list`).
// - `PHP static checks`: PHPStan (`composer phpstan`) and php-cs-fixer (`composer cs`).
// - `PHP Tests`: PHPUnit (`composer test`).
// - `JS tests`: the frontend build (`pnpm run build`).
//
// Left out on purpose, until their findings are cleaned up (a failing check on every pull request is not a signal):
// - `composer validate --strict` (the `version` field and the `@dev` constraints of the module packages, both removed in S2);
// - `composer audit` and `pnpm audit` (advisories in the current locks);
// - `tsc --noEmit` (`tsconfig.json` needs `ignoreDeprecations`, then 800+ type errors) and stylelint (no `.stylelintrc`);
// - ESLint, Prettier and a JS test runner (`pnpm test` runs PHPUnit): the project has none;
// - the pull request test build of the image (see `testDockerBuild`).
//
// The submodules (`src/GameModels`, `languages`, `modules/*`) are checked out by the job's Git behaviours
// ("Advanced sub-modules behaviours"), not by this file: the pipeline's `checkout scm` does not update them.
lsrPipeline(
    image: 'laser-arena-control',
    phpImage: 'php:8.4',
    // The tests copy `tests/private/config.ini` themselves; the boot check needs the same files and the DI/Latte temp directories.
    prepareCommand: 'mkdir -p temp/di temp/latte && (test -f private/config.ini || cp tests/private/config.ini private/config.ini) && php bin/console list --no-interaction',
    php: [
        composerValidate: false,
        phpstanCommand: 'composer phpstan',
        testCommand: 'composer test',
    ],
    // No ESLint, Prettier or JS tests: `Build` (the step's default additionalTests) is the only JS check.
    node: [
        eslint: false,
        prettier: false,
        typecheck: false,
        test: false,
    ],
    nodeStaticChecks: [],
    composerAudit: false,
    // `docker/Dockerfile` has no `production` target, builds RoadRunner with Velox from a BuildKit secret (`RT_TOKEN`)
    // and fetches the application with git when the container starts: a build of it here proves nothing about the code.
    testDockerBuild: false,
    deploy: [],
)
