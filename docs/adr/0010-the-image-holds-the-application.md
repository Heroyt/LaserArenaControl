---
status: accepted
date: 2026-12-25
deciders: eSoul
---

# The image holds the application, and an arena updates by changing its image

## Context

The image of an arena held only the tools: every start fetched the code from Git and built it, and the application
could update itself from Git. A start depended on the network, an arena ran whatever the branch held at that moment, and
going back needed the old code and a matching image.

## Decision

- Jenkins builds the finished application into two images, `production` and `web`, and publishes them to a public
  registry namespace of Laser Arena Control. A container downloads and builds nothing.
- A release has a version that is never overwritten; an arena pins it by version and digest. `stable` is a moving tag
  for people, not for arenas.
- The application does not update itself: the update endpoints are gone.
- An installation gives its database password itself; the image has none.
- A start adds only missing basic data. What an arena has set stays.
- The images carry the stock RoadRunner 3, a supported version; the development image takes it from the same stage.

**2026-12-26:** the images are built and published by the ordinary pipeline (`Jenkinsfile`, eSoul's shared
`lsrPipeline`), not by a release job of their own: no staging namespace, no promotion by digest, no Trivy gate. A build of
`next` publishes the tag `next` and, as versions, the Git tags on its commit. The registry cannot keep a tag from being
moved by a later build, so "a version is never overwritten" is no longer something a job enforces; an arena still pins
version and digest. No build moves a `stable` tag.

## Consequences

An update is a change of two lines and a restart, and so is going back, as long as the schema allows it. An arena moves
to the images as a new stack beside the old one ([docker/README.md](../../docker/README.md)). The paragraph of
[ADR-0006](0006-php-8-6.md) about `start.sh` and the in-app update describes the old stack only.

## Alternatives considered

- **Keep building at start:** an arena depends on GitHub, Composer and npm at every restart.
- **Static files from RoadRunner:** one image, but nginx in front of an arena would not serve its assets itself.
- **A private registry:** every arena would need a login.

## Implementation status as of 2026-12-26

`docker/Dockerfile`, `docker/production/`, `docker-compose.arena.yml`, `docker-compose.ci.yml`, `Jenkinsfile`.
Gaps: publication is switched off (`deploy: []`), and until it is on no build builds the images; the pipeline passes the
build no version, so a published image calls itself `dev`; no arena runs the images yet (No issue).
