<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Models\System;
use Lsr\Orm\Exceptions\ModelNotFoundException;

readonly class ModelLiveSystemDirectory implements LiveSystemDirectory
{
    public function ofTypes(array $types): array {
        $systems = [];
        foreach (System::getActive() as $system) {
            if ($system->id !== null && in_array($system->type->value, $types, true)) {
                $systems[(int) $system->id] = $system->type->value;
            }
        }
        return $systems;
    }

    public function resultsDir(int $systemId): ?string {
        try {
            $system = System::get($systemId);
        } catch (ModelNotFoundException) {
            return null;
        }
        $dir = $system->resultsDir;
        if ($system->type->value !== 'evo6' || $dir === '') {
            return null;
        }
        // Relative to LAC's root, as the results import job reads it.
        if ( ! str_starts_with($dir, DIRECTORY_SEPARATOR) && preg_match('/^[a-z]:[\/\\\\]/i', $dir) !== 1) {
            $dir = ROOT . $dir;
        }
        return rtrim($dir, '/\\') . '/';
    }
}
