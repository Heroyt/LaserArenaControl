<?php

declare(strict_types=1);

namespace App\Agent;

/**
 * The part of a system record an agent endpoint needs.
 */
final readonly class AgentSystem
{
    /**
     * @param string $type The game system type (`evo5`, `evo6`): the key of the result parser
     * @param string $resultsDir Where the console writes results, as LAC sees it (may be empty)
     */
    public function __construct(
        public int    $id,
        public string $name,
        public string $type,
        public string $resultsDir,
    ) {
    }

    /**
     * What an agent may call this system in `hello.system`.
     *
     * @return list<string>
     */
    public function identifiers(): array {
        return [(string) $this->id, $this->name];
    }
}
