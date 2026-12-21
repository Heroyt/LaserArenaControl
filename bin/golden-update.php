<?php

/**
 * Rewrites the golden JSON of every fixture in tests/Golden/games/ from the current code.
 *
 *     composer golden:update
 *
 * A regenerated diff is a change in what players or LaserLiga see: review every changed line before committing.
 */

declare(strict_types=1);

use Tests\Support\Golden\GoldenFixtures;

require __DIR__ . '/../tests/bootstrap.php';

$result = GoldenFixtures::regenerate();
foreach ($result['changed'] as $file) {
    echo "~ {$file}\n";
}
foreach ($result['removed'] as $file) {
    echo "- {$file} (no fixture)\n";
}
echo $result['written'] . ' fixture(s), ' . count($result['changed']) . ' golden file(s) changed, '
    . count($result['removed']) . " removed.\n";
if ($result['changed'] !== [] || $result['removed'] !== []) {
    echo "Review the diff (git diff tests/Golden) before committing: it is a change of the game results.\n";
}
