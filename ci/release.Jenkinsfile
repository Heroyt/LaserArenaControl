@Library(['dockerHelpers']) _

// Publication of the production images to the public registry (docker/README.md, "Publishing"). Not run by the checks:
// a separate job, started by hand with a version on the branch below, whose setup eSoul's infrastructure documentation
// holds. Do not run this file from another job.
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
    registryCredentialsId: 'laser-arena-registry',
    // Needs docker buildx, python3 and trivy.
    nodeLabel            : 'amd64',
    // Where each platform is smoke-tested: a builder of its own architecture, with Compose and python3.
    platforms            : ['linux/amd64': 'amd64', 'linux/arm64': 'arm64'],
]
def platforms = settings.platforms.keySet() as List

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

def repositories = { String registry -> settings.images.collect { image -> "${registry}/${image.name}" } }
// A login of this run only.
def withRegistry = { Closure action ->
    withPrivateDockerConfig {
        dockerRegistryLogin(registryUrl: settings.registryHost, credentialsId: settings.registryCredentialsId)
        action()
    }
}
def inspect = { String reference -> dockerInspectMultiArchImage(reference: reference, platforms: platforms) }
// The reference of one platform's image: pulled and read by it, never by the one of both platforms.
def platformReference = { String platform, String reference ->
    sh(returnStdout: true, script: "python3 docker/check-image.py --platform-reference ${platform} ${reference}").trim()
}

timeout(time: 240, unit: 'MINUTES') {
    if (params.ACTION == 'move-stable') {
        node(settings.nodeLabel) {
            dockerMoveReleaseTag(
                registryHost: settings.registryHost,
                registryCredentialsId: settings.registryCredentialsId,
                version: version,
                tag: 'stable',
                repositories: repositories(settings.publicRegistry),
            )
            currentBuild.keepLog = true
        }
        return
    }

    // A builder is held only while it works: the build below takes its own, and would otherwise wait for this one.
    String commit = null
    String stagingTag = null
    def missing = []
    node(settings.nodeLabel) {
        deleteDir()
        checkout scm
        commit = sh(returnStdout: true, script: 'git rev-parse HEAD').trim()
        String head = sh(returnStdout: true, script: "git ls-remote origin refs/heads/${settings.branch} | cut -f1").trim()
        if (commit != head) {
            error("This job must run on the head of ${settings.branch}, not ${commit}")
        }
        stagingTag = "${version}-${commit.take(12)}"
        // A repeated run keeps the digest it already staged, so a half published release can be finished.
        withRegistry {
            settings.images.each { image ->
                if (!inspect("${settings.stagingRegistry}/${image.name}:${stagingTag}").valid) {
                    missing << image
                }
            }
        }
        deleteDir()
    }
    // Every builder checks the branch out itself: it must still be at the commit that is released.
    def checkoutRelease = {
        deleteDir()
        checkout scm
        String head = sh(returnStdout: true, script: 'git rev-parse HEAD').trim()
        if (head != commit) {
            error("${settings.branch} moved during the release: start it again")
        }
    }

    stage('Build into staging') {
        String built = null
        node(settings.nodeLabel) { built = sh(returnStdout: true, script: 'date -u +%FT%TZ').trim() }
        missing.each { image ->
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

    // Checked and published by digest: what is tested below is what becomes public.
    def staged = [:]
    node(settings.nodeLabel) {
        checkoutRelease()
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
                        String one = platformReference(platform, reference)
                        sh "docker pull --platform ${platform} ${one} && python3 docker/check-image.py --platform ${platform} ${one}"
                    }
                    // The SBOM and provenance are published with the image.
                    sh """
                        docker buildx imagetools inspect ${reference} --format '{{json .Provenance}} {{json .SBOM}}' > attestations.json
                        python3 docker/check-image.py --text attestations.json
                    """
                }
            }
        }
        deleteDir()
    }

    stage('Smoke test') {
        parallel(platforms.collectEntries { platform ->
            [(platform): {
                node(settings.platforms[platform]) {
                    // These run at the same time: two agents of one machine may share their root and would be given the
                    // same directory.
                    ws("${env.WORKSPACE}-smoke-${settings.platforms[platform]}-${env.BUILD_NUMBER}") {
                        try {
                            checkoutRelease()
                            withRegistry {
                                def references = settings.images.collect { image -> platformReference(platform, staged[image.name]) }
                                references.each { reference -> sh "docker pull --platform ${platform} ${reference}" }
                                sh "sh docker/smoke-test.sh ${references[0]} ${references[1]}"
                            }
                        } finally {
                            // An aborted run may have been killed before it cleaned up.
                            sh(script: 'test ! -f docker/smoke-test.sh || sh docker/smoke-test.sh --down', returnStatus: true)
                            deleteDir()
                            dir("${pwd()}@tmp") { deleteDir() }
                        }
                    }
                }
            }]
        })
    }

    stage('Publish the version') {
        node(settings.nodeLabel) {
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
            // Jenkins deletes builds after 14 days; the record of a published version stays.
            currentBuild.keepLog = true
        }
    }
}
