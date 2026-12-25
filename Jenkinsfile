@Library(['dockerHelpers', 'testing', 'deploy', 'pipelines']) _

// Checks of Laser Arena Control on eSoul's shared `lsrPipeline` (library `pipelines`, see `pipelines/vars/lsrPipeline.txt` of the
// eSoul-cz/jenkins-libraries repository). The multibranch job builds `next` and pull requests into `next` and pushes
// nothing: there is no `deploy` rule, and publication is `ci/release.Jenkinsfile`, run by a separate job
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
// - `Production image amd64` and `Production image arm64`: `docker/ci-image.sh` on a builder of each architecture builds
//   the production and web images, reads every layer for secrets and runs the smoke test (`docker-compose.ci.yml`).
//
// Left out on purpose, until their findings are cleaned up (a failing check on every pull request is not a signal):
// - `composer validate --strict` (the `version` field and the `@dev` constraints of the module packages, both removed in S2);
// - `composer audit` and `pnpm audit` (advisories in the current locks);
// - type and lint checks of the Latte pages' TypeScript and SCSS (`tsconfig.json`: 800+ type errors).
//
// The step's own test build of the image is off (`testDockerBuild`): the two image checks above build it.
//
// The submodules (`src/GameModels`, `languages`) are checked out by the job's Git behaviours ("Advanced sub-modules
// behaviours"), not by this file: the pipeline's `checkout scm` does not update them.
lsrPipeline(
    image: 'laser-arena-control',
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
    // The image checks below build natively on both architectures; the step's own test build would repeat one of them.
    testDockerBuild: false,
    extraChecks: [
        'Production image amd64': { imageCheck('amd64') },
        'Production image arm64': { imageCheck('arm64') },
    ],
    // The image checks take minutes on two builders: a pull request runs them only when it touches the images, the
    // dependencies, the frontend build or what the start of a container runs. A branch build always does.
    changeFilter: [
        areas : [image: [add: [
            'composer.json', 'composer.lock', 'package.json', 'pnpm-lock.yaml', 'pnpm-workspace.yaml', 'esbuild.mjs', 'vite.config.ts',
            'postcss.config.cjs', 'tsconfig*.json', 'assets/**', 'templates/**', 'texts/**', 'languages', 'routes/**',
            'psr-worker.php', 'bin/**', 'include/**', 'config/**', 'src/Install/**', 'src/Core/**',
        ]]],
        stages: ['Production image amd64': ['image'], 'Production image arm64': ['image']],
    ],
    deploy: [],
)

/** Builds, scans and smoke-tests the images on the builder of one architecture. */
void imageCheck(String label) {
    node(label) {
        // A workspace of its own: two agents of one machine may share their root, and Jenkins then gives this check the
        // directory another part of the build works in. The build number keeps a second build of the branch out too.
        ws("${env.WORKSPACE}-image-${label}-${env.BUILD_NUMBER}") {
            try {
                deleteDir()
                checkout scm
                // The GitHub App's token only raises the download limit of composer (all packages are public); never an SSH key.
                withComposerBuildAuth([sshCredentials: false]) { Map build ->
                    sh(build.preamble + "sh docker/ci-image.sh ${build.flags}")
                }
            } finally {
                // An aborted run may have been killed before it cleaned up: by the names of this build and architecture.
                sh(script: 'test ! -f docker/ci-image.sh || sh docker/ci-image.sh --cleanup', returnStatus: true)
                deleteDir()
                dir("${pwd()}@tmp") { deleteDir() }
            }
        }
    }
}
