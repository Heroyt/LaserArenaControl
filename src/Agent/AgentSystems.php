<?php

declare(strict_types=1);

namespace App\Agent;

/**
 * Looks up the system record an agent token belongs to.
 */
interface AgentSystems
{
    public function find(int $systemId): ?AgentSystem;
}
