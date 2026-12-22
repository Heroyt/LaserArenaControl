<?php

declare(strict_types=1);

namespace App\Agent\Commands;

use App\Exceptions\ConnectionException;

/**
 * There is no agent to send the command to: none registered for the system, or it has not been heard from lately.
 */
class AgentUnavailableException extends ConnectionException
{
}
