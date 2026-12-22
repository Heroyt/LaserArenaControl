<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Agent\Commands\AgentCommandQueue;
use App\Agent\Protocol\AgentErrorCode;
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
    /** A body of agent messages: a few events, a state, replies; one line is at most 1 MiB. */
    public const int MAX_MESSAGES_BYTES = 8388608;
    /** The longest a request is held for commands; a proxy in front must allow 60 s of idle. */
    public const int MAX_WAIT_SECONDS = 50;

    public function __construct(
        private readonly DeviceRegistry      $registry,
        private readonly AgentMessageHandler $messages,
        private readonly AgentResultUploader $uploader,
        private readonly AgentCommandQueue $commands,
    ) {
    }

    public function messages(Request $request): ResponseInterface {
        $device = $this->authenticate($request);
        if ($device === null) {
            return $this->unauthorized();
        }

        $body = $this->readBody($request, self::MAX_MESSAGES_BYTES);
        if ($body === null) {
            return $this->tooLarge();
        }
        $wait = min(self::MAX_WAIT_SECONDS, max(0, (int) $request->getGet('wait', 0)));

        // Only a request with nothing in it is a long poll: a body is answered at once, `wait` or not.
        $poll = trim($body) === '';
        $answers = [];
        if ( ! $poll) {
            $answers = $this->messages->handleBody($device, $body);
        } elseif ($this->messages->hasSession($device)) {
            $this->messages->touch($device); // a sign of life
        } else {
            $answers[] = ['type' => 'error', 'code' => AgentErrorCode::INVALID->value, 'message' => 'Send hello first.'];
        }

        // Commands travel in the answer of any request. A poll with nothing to answer is held here, in Redis, with no
        // lock of the device held (the agent's other requests must go through meanwhile), until a command is queued
        // for the session it belongs to, the session ends, or the time is up.
        $session = $this->messages->session($device);
        $commands = $session === null ? [] : $this->commands->drain($device->id, $session, $poll ? $wait : 0);
        if ($poll && $wait > 0 && $session !== null) {
            $this->messages->touch($device);
        }

        $lines = '';
        foreach ([...$answers, ...array_map(static fn ($command): array => $command->toMessage(), $commands)] as $answer) {
            $lines .= json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        return $this->respond($lines, 200, ['Content-Type' => 'application/x-ndjson']);
    }

    public function results(Request $request): ResponseInterface {
        $device = $this->authenticate($request);
        if ($device === null) {
            return $this->unauthorized();
        }

        $body = $this->readBody($request, AgentResultUploader::MAX_BYTES);
        if ($body === null) {
            return $this->tooLarge();
        }

        $hash = $request->getHeaderLine('X-Result-Hash');
        $outcome = $this->uploader->upload(
            $device,
            $request->getHeaderLine('X-Result-File'),
            $hash === '' ? null : $hash,
            $body,
            sync: $request->getGet('process') === 'sync',
        );
        return $this->respond($outcome->body, $outcome->status);
    }

    /**
     * The body, unless it is larger than the limit; the size is checked before it is turned into a string.
     */
    private function readBody(Request $request, int $limit): ?string {
        $declared = $request->getHeaderLine('Content-Length');
        $stream = $request->getBody();
        if (($declared !== '' && (int) $declared > $limit) || ($stream->getSize() ?? 0) > $limit) {
            return null;
        }
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $data = '';
        while ( ! $stream->eof() && strlen($data) <= $limit) {
            $data .= $stream->read(65536);
        }
        return strlen($data) > $limit ? null : $data;
    }

    private function tooLarge(): ResponseInterface {
        return $this->respond(new ErrorResponse('The request body is too large.', ErrorType::VALIDATION), 413);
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
