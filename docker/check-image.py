#!/usr/bin/env python3
"""Fail when a layer of a built image holds a credential, a key, a password file or an arena's data.

    docker/check-image.py IMAGE [IMAGE ...]
    docker/check-image.py --platform linux/arm64 IMAGE [IMAGE ...]   # and require that this platform was read
    docker/check-image.py --platform-reference linux/arm64 NAME@DIGEST   # the digest of that platform in an index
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
    ('private or local configuration', re.compile(r'^var/www/(private|docker/private)/.|^var/www/config/.*\.local\.(neon|php|ini)$')),
    ("an arena's uploads, results or logs", re.compile(r'^var/www/(upload|lmx\d*|logs)/(.*/)?[^/]+\.[A-Za-z0-9]+$')),
    ('environment file', re.compile(r'(^|/)\.env([._-](?!example$)[^/]*)?$')),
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

# The names under which a password or a key is kept.
SECRET_WORD = r'(?:pass|passwd|password|secret|token|private_?key|api_?key|jwt_key)'

# A password or token with a value in a configuration file of the application (not of its dependencies): at the start of
# a line, in a list item or inside an inline map.
CONFIG_FILE = re.compile(r'^var/www/(?!vendor/|node_modules/).*\.(ini|neon|env|ya?ml|conf)$')
CONFIG_SECRET = re.compile(
    (
        r'(?im)(?:^[ \t]*(?:-[ \t]+)?|[{,][ \t]*)'
        r'[\'"]?[A-Za-z0-9_.\-]*' + SECRET_WORD + r'[\'"]?[ \t]*[=:][ \t]*'
        r'[\'"]?(?![\'"%$@{\[]|(?:null|true|false)\b)[^\s\'"#;,}]+'
    ).encode()
)

# The same written as a literal in the application's code or data: 'password' => '…', "token": "…", $secret = '…'.
CODE_FILE = re.compile(r'^var/www/(?!vendor/|node_modules/|dist/).*\.(php|json)$')
CODE_SECRET = re.compile(
    (
        r'(?i)(?:[\'"][A-Za-z0-9_.\-]*' + SECRET_WORD + r'[\'"][ \t]*(?:=>|:)|\$\w*' + SECRET_WORD + r'[ \t]*=(?!=))'
        r'[ \t]*([\'"])(?![%$@])(?:(?!\1)[^\n])+\1'
    ).encode()
)

# A password inside an address, such as a database DSN.
URL_SECRET = re.compile(rb'(?i)\b[a-z][a-z0-9+.\-]*://[^/\s\'"@:%$<{]*:(?![%$<{])[^/\s\'"@]+@')

# Names of environment variables and build arguments that must not carry a value in the image configuration.
SECRET_NAME = re.compile(r'(?i)(password|passwd|secret|token|private_?key|api_?key|jwt_key|composer_auth)')
# A value given to such a name in a command of the build history.
HISTORY_SECRET = re.compile(r'(?i)\b\w*' + SECRET_NAME.pattern.removeprefix('(?i)') + r'\w*=(?![\'"]{2}|\$)\S+')


def check_file(path, data):
    for rule, pattern in FORBIDDEN_PATHS:
        if pattern.search(path):
            yield rule
    for rule, pattern in SECRET_CONTENT:
        if pattern.search(data):
            yield rule
    if CONFIG_FILE.search(path) and CONFIG_SECRET.search(data):
        yield 'password or token in a configuration file'
    if CODE_FILE.search(path) and CODE_SECRET.search(data):
        yield 'password or token written in the code'
    if (CONFIG_FILE.search(path) or CODE_FILE.search(path)) and URL_SECRET.search(data):
        yield 'password in an address'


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
        if HISTORY_SECRET.search(command) or URL_SECRET.search(command.encode()):
            yield 'a password or token in a command of the build history'


def check_image(image, platform=None):
    findings = []
    with tempfile.TemporaryDirectory() as work:
        archive = os.path.join(work, 'image.tar')
        subprocess.run(['docker', 'save', '--output', archive, image], check=True)
        with tarfile.open(archive) as outer:
            for manifest in json.load(outer.extractfile('manifest.json')):
                config = json.load(outer.extractfile(manifest['Config']))
                read = f'{config.get("os")}/{config.get("architecture")}'
                # `docker save` gives the platform the daemon has, whatever platform was pulled last.
                if platform and read != platform:
                    findings.append(f'{image}: the image that was read is {read}, not {platform}')
                findings += [f'{image}: image configuration: {finding}' for finding in check_config(config)]
                files = 0
                for number, name in enumerate(manifest['Layers'], 1):
                    with tarfile.open(fileobj=outer.extractfile(name)) as layer:
                        for member in layer:
                            path = member.name.removeprefix('./').lstrip('/')
                            # Links too: a forbidden name is forbidden also as a link to another file.
                            if not member.isfile() and not member.issym() and not member.islnk():
                                continue
                            files += 1
                            data = layer.extractfile(member).read() if member.isfile() else b''
                            findings += [
                                f'{image}: layer {number}/{len(manifest["Layers"])}: /{path}: {rule}'
                                for rule in check_file(path, data)
                            ]
                print(f'{image}: {read}, {len(manifest["Layers"])} layers, {files} files read')
    print(f'{image}: {len(findings)} findings')
    return findings


def platform_reference(platform, reference):
    """The reference of one platform's image in a multi-platform one: pulled by it, nothing else can be read."""
    index = json.loads(
        subprocess.run(
            ['docker', 'buildx', 'imagetools', 'inspect', '--raw', reference], check=True, capture_output=True
        ).stdout
    )
    digests = [
        manifest['digest']
        for manifest in index.get('manifests', [])
        if f'{manifest.get("platform", {}).get("os")}/{manifest.get("platform", {}).get("architecture")}' == platform
    ]
    if len(digests) != 1:
        sys.exit(f'{reference}: {len(digests)} images of {platform}, expected one')
    return f'{reference.split("@")[0]}@{digests[0]}'


def self_test(image):
    """Plants keys, passwords and an arena file in layers that a later layer deletes."""
    # Named after the checked image, so that docker/ci-image.sh --cleanup finds what an interrupted run left.
    tag = 'lac-check-selftest:' + re.sub(r'[^\w.-]', '-', image)[-120:].lstrip('.-')
    # The values are made here, so that neither this file nor the repository holds anything that looks like a secret.
    value = 'planted-' + 'value'
    key = '-----BEGIN ' + 'PRIVATE KEY-----\n' + 'A' * 64 + '\n-----END ' + 'PRIVATE KEY-----\n'
    config = 'password or token in a configuration file'
    code = 'password or token written in the code'
    # path under /var/www: (content, the rules that must report it)
    planted = {
        'planted.key': (key, ['SSH or TLS key', 'private key']),
        'auth.json': (
            '{"github-oauth": {"github.com": "' + 'ghp_' + 'x' * 36 + '"}}\n',
            ['registry or package credentials', 'GitHub token'],
        ),
        'config/planted.neon': (f'parameters:\n\tdb:\n\t\tpassword: {value}\n', [config]),
        'config/inline.neon': (f'db: {{user: root, password: {value}}}\n', [config]),
        'config/number.ini': ('password = ' + '918273\n', [config]),
        'config/camel.yml': (f'privateKey: {value}\n', [config]),
        'config/list.yml': (f'environment:\n  - PLANTED_JWT_KEY={value}\n', [config]),
        'config/address.neon': (f'dsn: mysql://root:{value}@db/lac\n', ['password in an address']),
        'config/di/services.local.neon': ('parameters: []\n', ['private or local configuration']),
        'src/planted.php': (f"<?php\nreturn ['password' => '{value}'];\n", [code]),
        'src/planted.json': (f'{{"password": "{value}"}}\n', [code]),
        '.env-prod': ('APP_NAME=planted\n', ['environment file']),
    }
    # The same file under a forbidden name too: a hard link.
    linked = 'planted-link.key'
    with tempfile.TemporaryDirectory() as context:
        for name, (content, _) in planted.items():
            path = os.path.join(context, 'www', name)
            os.makedirs(os.path.dirname(path), exist_ok=True)
            with open(path, 'w') as file:
                file.write(content)
        with open(os.path.join(context, 'Dockerfile'), 'w') as file:
            file.write(
                f'FROM {image}\nUSER root\n'
                'COPY www /var/www/\n'
                f'RUN echo x >/var/www/linked && ln /var/www/linked /var/www/{linked}\n'
                'ARG PLANTED_PASSWD\nRUN true\n'
                'RUN cd /var/www && rm ' + ' '.join([*planted, 'linked', linked]) + '\n'
            )
        try:
            subprocess.run(
                ['docker', 'build', '--quiet', '--build-arg', f'PLANTED_PASSWD={value}', '--tag', tag, context],
                check=True,
                stdout=subprocess.DEVNULL,
            )
            findings = check_image(tag)
        finally:
            signal.signal(signal.SIGTERM, signal.SIG_IGN)
            subprocess.run(['docker', 'rmi', tag], check=False, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            signal.signal(signal.SIGTERM, terminated)
    expected = [f'/var/www/{name}: {rule}' for name, (_, rules) in planted.items() for rule in rules]
    expected.append(f'/var/www/{linked}: SSH or TLS key')
    expected.append('a password or token in a command of the build history')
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
    if len(arguments) == 3 and arguments[0] == '--platform-reference':
        print(platform_reference(arguments[1], arguments[2]))
        return 0
    platform = None
    if len(arguments) > 2 and arguments[0] == '--platform':
        platform, arguments = arguments[1], arguments[2:]
    if not arguments or arguments[0].startswith('-'):
        print(__doc__, file=sys.stderr)
        return 2
    findings = [finding for image in arguments for finding in check_image(image, platform)]
    for finding in findings:
        print(finding)
    return 1 if findings else 0


if __name__ == '__main__':
    signal.signal(signal.SIGTERM, terminated)
    sys.exit(main(sys.argv[1:]))
