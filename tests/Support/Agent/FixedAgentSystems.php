<?php

declare(strict_types=1);

namespace Tests\Support\Agent;

use App\Agent\AgentSystem;
use App\Agent\AgentSystems;

final readonly class FixedAgentSystems implements AgentSystems
{
    /**
     * @param array<int, AgentSystem> $systems
     */
    public function __construct(private array $systems) {
    }

    public function find(int $systemId): ?AgentSystem {
        return $this->systems[$systemId] ?? null;
    }
}
