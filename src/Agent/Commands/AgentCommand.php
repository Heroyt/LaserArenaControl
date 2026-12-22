<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * One command for the agent. `params` are the fields of the message besides `type` and `id` (`mode`, and for a load the
 * game file the console is to read).
 */
final readonly class AgentCommand
{
    /**
     * @param array<string, string> $params
     */
    public function __construct(
        public string           $id,
        public AgentCommandType $type,
        public array            $params = [],
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toMessage(): array {
        return ['type' => $this->type->value, 'id' => $this->id] + $this->params;
    }
}
