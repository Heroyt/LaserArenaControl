<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Agent\Protocol\AgentMessageHandler;
use App\Agent\Results\AgentResultUploader;
use App\Devices\Device;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;

/**
 * What the LaserMaxx PC agent calls (LAC-34, `docs/protocol.md` of lac-agent). Every call carries the agent's own
 * token in `X-Device-Token`; the token fixes the system, so an agent cannot talk for another one.
 *
 * - `POST /api/agent/v0/messages`: NDJSON, the agent's messages (`hello`, `state`, `ping`, `result`, ...); the
 *   answer is NDJSON with LAC's messages (`welcome`, `pong`, `error`).
 * - `POST /api/agent/v0/results`: the raw `.game` file; see {@see AgentResultUploader} for the answers.
 */
class AgentEndpoint extends ApiController
{
    public const string TOKEN_HEADER = 'X-Device-Token';

    public function __construct(
        private readonly DeviceRegistry      $registry,
        private readonly AgentMessageHandler $messages,
        private readonly AgentResultUploader $uploader,
    ) {
    }

    public function messages(Request $request): ResponseInterface {
        $device = $this->authenticate($request);
        if ($device === null) {
            return $this->unauthorized();
        }

        $answers = $this->messages->handleBody($device, (string) $request->getBody());
        $lines = '';
        foreach ($answers as $answer) {
            $lines .= json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        return $this->respond($lines, 200, ['Content-Type' => 'application/x-ndjson']);
    }

    public function results(Request $request): ResponseInterface {
        $device = $this->authenticate($request);
        if ($device === null) {
            return $this->unauthorized();
        }

        $hash = $request->getHeaderLine('X-Result-Hash');
        $outcome = $this->uploader->upload(
            $device,
            $request->getHeaderLine('X-Result-File'),
            $hash === '' ? null : $hash,
            (string) $request->getBody(),
            sync: $request->getGet('process') === 'sync',
        );
        return $this->respond($outcome->body, $outcome->status);
    }

    private function authenticate(Request $request): ?Device {
        $token = $request->getHeaderLine(self::TOKEN_HEADER);
        if ($token === '') {
            return null;
        }
        $device = $this->registry->authenticate($token);
        return $device?->type === DeviceType::AGENT ? $device : null;
    }

    private function unauthorized(): ResponseInterface {
        return $this->respond(
            new ErrorResponse('The device token is missing or not accepted.', ErrorType::ACCESS),
            401,
        );
    }
}
