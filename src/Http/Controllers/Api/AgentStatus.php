<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Agent\AgentStatusReader;
use App\Models\System;
use Lsr\Core\Controllers\ApiController;
use Psr\Http\Message\ResponseInterface;

class AgentStatus extends ApiController
{
    public function __construct(private readonly AgentStatusReader $reader) {
    }

    /**
     * The connection state of the agent of every system.
     */
    public function list(): ResponseInterface {
        $agents = [];
        foreach (System::getAll() as $system) {
            $agents[] = ['system' => ['id' => $system->id, 'name' => $system->name]]
                + $this->reader->forSystem((int) $system->id)->toArray();
        }
        return $this->respond(['agents' => $agents]);
    }
}
