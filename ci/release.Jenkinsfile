@Library(['dockerHelpers']) _

// Publication of the production images to the public registry. NOT run by the checks job: a Jenkins job of its own, in
// its own folder, is the only place that holds the credential below (docker/README.md, "Publishing", says what has to be
// set up in Jenkins; without it this file protects nothing). Started by hand with a version, on the branch below.
//
// publish: build both architectures into the private staging namespace, check what was pushed, copy the same digest to
// the public namespace. move-stable: point `stable` at a published version.

// Every setting of the publication, here and nowhere else.
def settings = [
    enabled              : false,
    // The branch the job reads this file and the sources from.
    branch               : 'next',
    registryHost         : 'rg.fr-par.scw.cloud',
    stagingRegistry      : 'rg.fr-par.scw.cloud/laser-arena-staging',
    publicRegistry       : 'rg.fr-par.scw.cloud/laser-arena',
    images               : [
        [name: 'laser-arena-control', target: 'production'],
        [name: 'laser-arena-control-web', target: 'web'],
    ],
    // One key reaches both namespaces of the registry project.
    registryCredentialsId: 'laser-arena-registry',
    // Needs docker buildx, python3 and trivy.
    nodeLabel            : 'amd64',
]
def platforms = ['linux/amd64', 'linux/arm64']

properties([
    disableConcurrentBuilds(),
    parameters([
        string(name: 'VERSION', description: 'The version, such as 1.0.0 or 1.0.0-rc.1. A published one is never overwritten.'),
        choice(name: 'ACTION', choices: ['publish', 'move-stable'], description: 'Publish the head of the branch, or move `stable` to a published version.'),
    ]),
])

if (!settings.enabled) {
    echo 'Publishing is switched off (settings.enabled in ci/release.Jenkinsfile): nothing is built, no credential is used.'
    return
}
if (env.CHANGE_ID) {
    error('A release is never made from a pull request')
}
String version = (params.VERSION ?: '').trim()
if (!(version ==~ /\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?/)) {
    error("VERSION must be a version such as 1.0.0 or 1.0.0-rc.1, not '${version}'")
}

node(settings.nodeLabel) {
    timeout(time: 180, unit: 'MINUTES') {
        deleteDir()
        def repositories = { String registry -> settings.images.collect { image -> "${registry}/${image.name}" } }

        if (params.ACTION == 'move-stable') {
            dockerMoveReleaseTag(
                registryHost: settings.registryHost,
                registryCredentialsId: settings.registryCredentialsId,
                version: version,
                tag: 'stable',
                repositories: repositories(settings.publicRegistry),
            )
            return
        }

        checkout scm
        String commit = sh(returnStdout: true, script: 'git rev-parse HEAD').trim()
        def branchHead = { sh(returnStdout: true, script: "git ls-remote origin refs/heads/${settings.branch} | cut -f1").trim() }
        if (commit != branchHead()) {
            error("This job must run on the head of ${settings.branch}, not ${commit}")
        }
        String stagingTag = "${version}-${commit.take(12)}"
        String built = sh(returnStdout: true, script: 'date -u +%FT%TZ').trim()
        // LAC's key has its own Docker login (privateLogin, withPrivateDockerConfig): the agents share one login per
        // registry host, and another build's key would be replaced under it.
        def withRegistry = { Closure action ->
            withPrivateDockerConfig {
                dockerRegistryLogin(registryUrl: settings.registryHost, credentialsId: settings.registryCredentialsId)
                action()
            }
        }
        def inspect = { String reference -> dockerInspectMultiArchImage(reference: reference, platforms: platforms) }

        stage('Build into staging') {
            settings.images.each { image ->
                String reference = "${settings.stagingRegistry}/${image.name}:${stagingTag}"
                boolean staged = false
                // A repeated run keeps the digest it already staged, so a half published release can be finished.
                withRegistry { staged = inspect(reference).valid }
                if (!staged) {
                    dockerBuildMultiArch(
                        registry: settings.stagingRegistry,
                        registryHost: settings.registryHost,
                        registryCredentialsId: settings.registryCredentialsId,
                        privateLogin: true,
                        // All packages are public downloads: the GitHub App's token against the request limit, never its SSH key.
                        composerAuth: [sshCredentials: false],
                        image: image.name,
                        contextDir: '.',
                        dockerfile: 'docker/Dockerfile',
                        target: image.target,
                        tags: [stagingTag],
                        dockerfileArgs: [LAC_VERSION: version, GIT_COMMIT: commit, BUILD_TIME: built],
                        sbom: true,
                        provenance: 'min',
                        // A build cache in the registry holds every intermediate layer, which nothing checks.
                        registryCache: [],
                    )
                }
            }
            // Each architecture's builder checks the branch out itself: had the branch moved, they could differ.
            if (commit != branchHead()) {
                error("${settings.branch} moved while the images were built: start the release again")
            }
        }

        // Checked and published by digest: what is tested below is what becomes public.
        def staged = [:]
        withRegistry {
            stage('Check what was pushed') {
                // An urgent exception to the vulnerability stop, each with a statement and an end (expired_at).
                String ignore = fileExists('.trivyignore.yaml') ? '--ignorefile .trivyignore.yaml' : ''
                settings.images.each { image ->
                    def inspection = inspect("${settings.stagingRegistry}/${image.name}:${stagingTag}")
                    if (!inspection.valid) {
                        error("The staged image of ${image.name} is unreadable or lacks a platform")
                    }
                    String reference = inspection.immutableReference
                    staged[image.name] = reference
                    platforms.each { platform ->
                        // Secrets in any layer, also a deleted one; critical weaknesses that have a fix.
                        sh "trivy image --image-src remote --platform ${platform} --scanners secret --image-config-scanners secret --exit-code 1 ${reference}"
                        sh "trivy image --image-src remote --platform ${platform} --scanners vuln --severity CRITICAL --ignore-unfixed ${ignore} --exit-code 1 ${reference}"
                        // Files that never belong in the image, in every layer.
                        sh "docker pull --platform ${platform} ${reference} && python3 docker/check-image.py ${reference}"
                    }
                    // The SBOM and provenance are published with the image.
                    sh """
                        docker buildx imagetools inspect ${reference} --format '{{json .Provenance}} {{json .SBOM}}' > attestations.json
                        python3 docker/check-image.py --text attestations.json
                    """
                }
            }

            stage('Smoke test') {
                def references = settings.images.collect { image -> staged[image.name] }
                references.each { reference -> sh "docker pull --platform linux/amd64 ${reference}" }
                sh "sh docker/smoke-test.sh ${references[0]} ${references[1]}"
            }
        }

        stage('Publish the version') {
            // Copies the checked digests (both platforms, SBOM, provenance); refuses a version that holds anything else.
            def release = dockerPromoteImages(
                registryHost: settings.registryHost,
                registryCredentialsId: settings.registryCredentialsId,
                version: version,
                images: settings.images.collect { image ->
                    [source: staged[image.name], target: "${settings.publicRegistry}/${image.name}"]
                },
            )
            release.images.each { published -> echo "Arenas pin: ${published.reference}" }
        }
        deleteDir()
    }
}
