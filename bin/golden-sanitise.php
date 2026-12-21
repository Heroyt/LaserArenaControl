<?php

/**
 * Adds LaserMaxx `.game` result files to the golden-file fixtures (tests/Golden/games/).
 *
 * Every file is stripped of personal data (player names, user codes, custom team names, result links, see
 * Tests\Support\Golden\GameFileSanitiser), stored under a descriptive name and gets its golden JSON generated.
 *
 *     php bin/golden-sanitise.php path/to/0123.game [more.game | directory ...]
 *     composer golden:add -- path/to/0123.game
 *
 * Never copy a raw result file into tests/Golden/games/ by hand: the fixtures test rejects real names.
 */

declare(strict_types=1);

use Nette\Utils\Strings;
use Tests\Support\Golden\GameFileSanitiser;
use Tests\Support\Golden\GoldenFixtures;

require __DIR__ . '/../tests/bootstrap.php';

$inputs = array_slice($argv, 1);
if ($inputs === [] || in_array('--help', $inputs, true) || in_array('-h', $inputs, true)) {
    fwrite(STDERR, "Usage: php bin/golden-sanitise.php <file.game|directory>...\n");
    exit($inputs === [] ? 2 : 0);
}

$sources = [];
foreach ($inputs as $input) {
    if (is_dir($input)) {
        $found = glob(rtrim($input, '/') . '/*.game') ?: [];
        sort($found);
        array_push($sources, ...$found);
    } elseif (is_file($input)) {
        $sources[] = $input;
    } else {
        fwrite(STDERR, "Not a file or directory: {$input}\n");
        exit(2);
    }
}

$sanitiser = new GameFileSanitiser();
$added = 0;
foreach ($sources as $source) {
    $contents = file_get_contents($source);
    if ($contents === false) {
        fwrite(STDERR, "Cannot read {$source}\n");
        exit(1);
    }
    $clean = $sanitiser->sanitise($contents);
    $findings = $sanitiser->findPersonalData($clean);
    if ($findings !== []) {
        fwrite(STDERR, "Refusing {$source}, personal data left: " . implode('; ', $findings) . "\n");
        exit(1);
    }

    // <system>-<console version>-<source name>-<profile title>.game
    $system = preg_match('/SITE\{.*EVO-6 MAXX\}#/', $clean) === 1 ? 'evo6' : 'evo5';
    $version = preg_match('/SITE\{[^,}]*,\s*(\d+)\s*,/', $clean, $m) === 1 ? $m[1] : 'unknown';
    $title = preg_match('/STYLE\{([^,}]*),/', $clean, $m) === 1 ? $m[1] : '';
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(Strings::toAscii($title))) ?? '', '-');
    $stem = preg_replace('/[^A-Za-z0-9_-]+/', '', pathinfo($source, PATHINFO_FILENAME));
    $name = implode('-', array_filter([$system, $version, $stem, substr($slug, 0, 30)], static fn(?string $part) => $part !== null && $part !== ''));

    // The same source name can exist in several folders: keep both unless it is the very same sanitised file.
    $unique = $name;
    for ($i = 2; is_file($target = GoldenFixtures::dir() . $unique . GoldenFixtures::GAME_SUFFIX); $i++) {
        if (file_get_contents($target) === $clean) {
            echo "= {$unique} (already a fixture)\n";
            continue 2;
        }
        $unique = $name . '-' . $i;
    }
    $name = $unique;
    file_put_contents($target, $clean);
    echo "+ {$name}  <-  {$source}\n";
    $added++;
}

$result = GoldenFixtures::regenerate();
echo "{$added} fixture(s) added, " . count($result['changed']) . " golden file(s) written.\n";
echo "Review the new tests/Golden/games/*.golden.json files before committing them.\n";
