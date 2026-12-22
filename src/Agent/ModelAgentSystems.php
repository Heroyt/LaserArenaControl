<?php

declare(strict_types=1);

namespace App\Agent;

use App\Models\System;
use Lsr\Orm\Exceptions\ModelNotFoundException;

readonly class ModelAgentSystems implements AgentSystems
{
    public function find(int $systemId): ?AgentSystem {
        try {
            $system = System::get($systemId);
        } catch (ModelNotFoundException) {
            return null;
        }
        return new AgentSystem($systemId, $system->name, $system->type->value, $system->resultsDir);
    }
}
