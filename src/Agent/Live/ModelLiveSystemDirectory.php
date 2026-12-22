<?php

declare(strict_types=1);

namespace App\Agent\Live;

use App\Models\System;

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
}
