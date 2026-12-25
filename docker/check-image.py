#!/usr/bin/env python3
"""Fail when a layer of a built image holds a credential, a key, a password file or an arena's data.

    docker/check-image.py IMAGE [IMAGE ...]
    docker/check-image.py --text FILE           # text published beside an image (attestations)
    docker/check-image.py --self-test IMAGE     # plant secrets in a copy of IMAGE and require the check to find them

Every layer is read, so a file that a later layer deletes is still found. The images are public. Matched values are
never printed. Standard library and the docker command only.
"""

import json
import os
import re
import signal
import subprocess
import sys
import tarfile
import tempfile

# Paths inside the image (without the leading slash) that must not exist in any layer.
FORBIDDEN_PATHS = [
    ('private or local configuration', re.compile(r'^var/www/(private|docker/private)/.')),
    ("an arena's uploads, results or logs", re.compile(r'^var/www/(upload|lmx\d*|logs)/(.*/)?[^/]+\.[A-Za-z0-9]+$')),
    ('environment file', re.compile(r'(^|/)\.env(\.(?!example$)[^/]*)?$')),
    ('registry or package credentials', re.compile(r'(^|/)(auth\.json|\.npmrc|\.netrc|\.git-credentials|docker-config\.ini)$')),
    ('SSH or TLS key', re.compile(r'(^|/)(id_rsa|id_dsa|id_ecdsa|id_ed25519)$|\.(key|p12|pfx)$')),
    ("the self-signed certificate of the development stack", re.compile(r'(^|/)nginx-selfsigned\.')),
    # Not in vendor/: dependencies ship sample dumps, and nothing of an arena is ever written there.
    ('database dump or result file', re.compile(r'^(?!var/www/vendor/).*\.(sql|sql\.gz|dump)$|^var/www/(?!vendor/).*\.game$')),
    ('git metadata', re.compile(r'(^|/)\.git/')),
]

# Content no file may hold, wherever it lies.
SECRET_CONTENT = [
    ('private key', re.compile(rb'-----BEGIN [A-Z ]*PRIVATE KEY(?: BLOCK)?-----\\?r?\\?n?\s*(?:[A-Za-z0-9+/=]{40,}|Proc-Type:)')),
    ('GitHub token', re.compile(rb'\b(?:gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{60,})')),
    ('npm token', re.compile(rb'\bnpm_[A-Za-z0-9]{36}\b|_authToken=[^\s$"\']{8,}')),
    ('Composer credentials', re.compile(rb'"(?:github-oauth|gitlab-token|http-basic|bearer)"\s*:\s*\{\s*"[^"]+"\s*:\s*(?:"[^"$]{8,}"|\{)')),
    ('cloud access key', re.compile(rb'\b(?:AKIA[0-9A-Z]{16}|SCW[A-Z0-9]{17})\b')),
]

# A password or token with a value in a configuration file of the application (not of its dependencies).
CONFIG_FILE = re.compile(r'^var/www/(?!vendor/|node_modules/).*\.(ini|neon|env|ya?ml|conf)$')
CONFIG_SECRET = re.compile(
    rb'(?im)^[ \t]*[\'"]?[A-Za-z0-9_.\-]*(?:pass|password|secret|token|api_?key|jwt_key)[\'"]?[ \t]*[=:][ \t]*'
    rb'(?![\'"]{2}|[%$@]|null\b|true\b|false\b|\d+[ \t]*$)[\'"]?[^\s\'"#;]+'
)

# Names of environment variables and build arguments that must not carry a value in the image configuration.
SECRET_NAME = re.compile(r'(?i)(password|passwd|secret|token|private_key|api_?key|jwt_key|composer_auth)')


def check_file(path, data):
    for rule, pattern in FORBIDDEN_PATHS:
        if pattern.search(path):
            yield rule
    for rule, pattern in SECRET_CONTENT:
        if pattern.search(data):
            yield rule
    if CONFIG_FILE.search(path) and CONFIG_SECRET.search(data):
        yield 'password or token in a configuration file'


def check_config(config):
    for entry in config.get('config', {}).get('Env') or []:
        name, _, value = entry.partition('=')
        if value and SECRET_NAME.search(name):
            yield f'environment variable {name} of the image'
    for step in config.get('history') or []:
        command = step.get('created_by', '')
        for rule, pattern in SECRET_CONTENT:
            if pattern.search(command.encode()):
                yield f'{rule} in the build history'
        if re.search(r'(?i)\b\w*(password|secret|token|composer_auth)\w*=(?![\'"]{2}|\$)\S+', command):
            yield 'a password or token in a command of the build history'


def check_image(image):
    findings = []
    with tempfile.TemporaryDirectory() as work:
        archive = os.path.join(work, 'image.tar')
        subprocess.run(['docker', 'save', '--output', archive, image], check=True)
        with tarfile.open(archive) as outer:
            manifest = json.load(outer.extractfile('manifest.json'))[0]
            config = json.load(outer.extractfile(manifest['Config']))
            findings += [f'{image}: image configuration: {finding}' for finding in check_config(config)]
            files = 0
            for number, name in enumerate(manifest['Layers'], 1):
                with tarfile.open(fileobj=outer.extractfile(name)) as layer:
                    for member in layer:
                        path = member.name.removeprefix('./').lstrip('/')
                        if not member.isfile() and not member.issym():
                            continue
                        files += 1
                        data = layer.extractfile(member).read() if member.isfile() else b''
                        findings += [
                            f'{image}: layer {number}/{len(manifest["Layers"])}: /{path}: {rule}'
                            for rule in check_file(path, data)
                        ]
    print(f'{image}: {len(manifest["Layers"])} layers, {files} files read, {len(findings)} findings')
    return findings


def self_test(image):
    """Plants a key, a token and an arena file in a layer that a later layer deletes."""
    tag = f'lac-check-selftest:{os.getpid()}'
    with tempfile.TemporaryDirectory() as context:
        # The values are made here, so that neither this file nor the repository holds anything that looks like a secret.
        planted = {
            'planted.key': '-----BEGIN ' + 'PRIVATE KEY-----\n' + 'A' * 64 + '\n-----END ' + 'PRIVATE KEY-----\n',
            'auth.json': '{"github-oauth": {"github.com": "' + 'ghp_' + 'x' * 36 + '"}}\n',
            'config.neon': 'parameters:\n\tdb:\n\t\tpassword: ' + 'planted-password' + '\n',
        }
        for name, content in planted.items():
            with open(os.path.join(context, name), 'w') as file:
                file.write(content)
        with open(os.path.join(context, 'Dockerfile'), 'w') as file:
            file.write(
                f'FROM {image}\nUSER root\n'
                'COPY planted.key auth.json /var/www/\nCOPY config.neon /var/www/config/planted.neon\n'
                'RUN rm /var/www/planted.key /var/www/auth.json /var/www/config/planted.neon\n'
            )
        subprocess.run(['docker', 'build', '--quiet', '--tag', tag, context], check=True, stdout=subprocess.DEVNULL)
    try:
        findings = check_image(tag)
    finally:
        subprocess.run(['docker', 'rmi', tag], check=False, stdout=subprocess.DEVNULL)
    expected = [
        '/var/www/planted.key: SSH or TLS key',
        '/var/www/planted.key: private key',
        '/var/www/auth.json: registry or package credentials',
        '/var/www/auth.json: GitHub token',
        '/var/www/config/planted.neon: password or token in a configuration file',
    ]
    missed = [line for line in expected if not any(finding.endswith(line) for finding in findings)]
    for line in missed:
        print(f'self-test: NOT FOUND: {line}')
    if not missed:
        print(f'self-test: all {len(expected)} planted findings reported, although a later layer deletes the files')
    return 1 if missed else 0


def terminated(number, frame):
    """TERM ends the script like an error: temporary files and the image of the self-test are removed."""
    sys.exit(128 + number)


def check_text(path):
    """Text published beside an image, such as its attestations: only the content rules apply."""
    with open(path, 'rb') as file:
        data = file.read()
    findings = [f'{path}: {rule}' for rule, pattern in SECRET_CONTENT if pattern.search(data)]
    print(f'{path}: {len(data)} bytes read, {len(findings)} findings')
    for finding in findings:
        print(finding)
    return 1 if findings else 0


def main(arguments):
    if len(arguments) == 2 and arguments[0] == '--text':
        return check_text(arguments[1])
    if len(arguments) == 2 and arguments[0] == '--self-test':
        return self_test(arguments[1])
    if not arguments or arguments[0].startswith('-'):
        print(__doc__, file=sys.stderr)
        return 2
    findings = [finding for image in arguments for finding in check_image(image)]
    for finding in findings:
        print(finding)
    return 1 if findings else 0


if __name__ == '__main__':
    signal.signal(signal.SIGTERM, terminated)
    sys.exit(main(sys.argv[1:]))
