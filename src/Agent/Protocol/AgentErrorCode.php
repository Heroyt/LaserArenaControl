<?php

declare(strict_types=1);

namespace App\Agent\Protocol;

/**
 * The codes of `error` and of a failed `reply` (docs/protocol.md of the agent).
 */
enum AgentErrorCode: string
{
    case UNAUTHORIZED = 'unauthorized';
    case UNSUPPORTED_VERSION = 'unsupportedVersion';
    case INVALID = 'invalid';
    case BUSY = 'busy';
    case UNSUPPORTED = 'unsupported';
    case CONSOLE = 'console';
    case TIMEOUT = 'timeout';
    case INTERNAL = 'internal';
}
