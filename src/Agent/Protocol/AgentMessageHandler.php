<?php

declare(strict_types=1);

namespace App\Agent\Protocol;

use App\Agent\AgentSystems;
use App\Agent\Commands\AgentCommandQueue;
use App\Agent\Commands\AgentReply;
use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\State\AgentConnection;
use App\Agent\State\AgentStateStore;
use App\Core\Telemetry\Telemetry;
use App\Devices\Device;
use App\Http\Controllers\Api\AgentEndpoint;
use App\Packs\PackIntake;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * LAC's side of the agent protocol (`docs/protocol.md` of lac-agent, version 0): the messages an agent sends and what
 * LAC answers. It knows nothing of the transport; {@see AgentEndpoint} carries the messages
 * over HTTPS. The handler holds no state of its own (the state is in the {@see AgentStateStore}), so it is safe in a
 * long-running worker.
 *
 * Messages that carry personal data (`liveEvent` rankings) are never written to a log here.
 */
readonly class AgentMessageHandler
{
    public const int PROTOCOL_VERSION = 0;
    /** An agent that was not heard from for this many heartbeats is considered offline. */
    public const int OFFLINE_AFTER_HEARTBEATS = 2;
    public const int MAX_LINE_BYTES = 1048576;
    /** The lock of a device's body is released by then even when the worker dies holding it. */
    public const float LOCK_TTL_SECONDS = 30.0;

    private const int MAX_TEXT = 200;
    private const array CONSOLE_STATES = ['STANDBY', 'ARMED', 'PLAYING', 'DOWNLOAD', 'UNKNOWN'];
    private const array PHASES = ['idle', 'setup', 'entry', 'playing', 'over', 'results'];
    private const array RESULT_STATUSES = ['queued', 'uploaded', 'retry', 'rejected'];

    public function __construct(
        private AgentStateStore $store,
        private AgentSystems    $systems,
        private ClockInterface  $clock,
        private LockFactory     $locks,
        private AgentCommandQueue $commands,
        private LiveEventIntake $live,
        private int             $heartbeatSeconds = 15,
        private ?PackIntake     $packs = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Whether the device has said `hello` lately.
     */
    public function hasSession(Device $device): bool {
        return $device->systemId !== null && $this->store->connection($device->id) !== null;
    }

    /**
     * The current session of the device (`welcome.session`), or null before its `hello`.
     */
    public function session(Device $device): ?string {
        return $device->systemId === null ? null : $this->store->connection($device->id)?->session;
    }

    /**
     * An empty request (the agent's long poll) is a sign of life.
     */
    public function touch(Device $device): void {
        $lock = $this->locks->createLock('agent-messages-' . $device->id, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            $connection = $this->store->connection($device->id);
            if ($connection !== null) {
                $this->store->saveConnection($device->id, $connection->withSeen($this->clock->now()));
            }
        } finally {
            $lock->release();
        }
    }

    public function heartbeatSeconds(): int {
        return $this->heartbeatSeconds;
    }

    /**
     * Handle every line of an NDJSON body in order.
     *
     * @return list<array<string, mixed>> The messages LAC sends back, in order
     */
    public function handleBody(Device $device, string $body): array {
        // One body of a device at a time: every message reads the connection record and writes it back, so two
        // bodies running on two workers would let an older snapshot overwrite a newer one.
        $lock = $this->locks->createLock('agent-messages-' . $device->id, self::LOCK_TTL_SECONDS);
        $lock->acquire(true);
        try {
            return $this->handleLines($device, $body);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function handleLines(Device $device, string $body): array {
        $answers = [];
        /** @var list<array<string, mixed>> $liveEvents */
        $liveEvents = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (trim($line) === '') {
                continue; // a blank line is a keep-alive
            }
            if (strlen($line) > self::MAX_LINE_BYTES) {
                $answers[] = $this->error(AgentErrorCode::INVALID, 'The message is too long.');
                continue;
            }
            try {
                $message = json_decode($line, true, LiveEvent::JSON_DEPTH, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $answers[] = $this->error(AgentErrorCode::INVALID, 'The message is not JSON.');
                continue;
            }
            if ( ! is_array($message) || array_is_list($message) || ! isset($message['type']) || ! is_string($message['type'])) {
                $answers[] = $this->error(AgentErrorCode::INVALID, 'The message has no type.');
                continue;
            }
            /** @var array<string, mixed> $message */
            if ($message['type'] === 'liveEvent') {
                $liveEvents[] = $message;
                continue;
            }
            if ($message['type'] === 'hello' && $liveEvents !== []) {
                // The events before a new `hello` belong to the run that sent them, not to the one it opens.
                array_push($answers, ...$this->handleLiveEvents($device, $liveEvents));
                $liveEvents = [];
            }
            array_push($answers, ...$this->handle($device, $message));
        }
        if ($liveEvents !== []) {
            array_push($answers, ...$this->handleLiveEvents($device, $liveEvents));
        }
        return $answers;
    }

    /**
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private function handle(Device $device, array $message): array {
        $type = $message['type'] ?? null;
        if ($type === 'hello') {
            return [$this->hello($device, $message)];
        }

        $connection = $device->systemId === null ? null : $this->store->connection($device->id);
        if ($connection === null) {
            return [$this->error(AgentErrorCode::INVALID, 'Send hello first.')];
        }
        $now = $this->clock->now();

        switch ($type) {
            case 'ping':
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [['type' => 'pong', 'at' => $this->text($message['at'] ?? null) ?? $this->time($now)]];
            case 'state':
                $this->store->saveConnection($device->id, $connection->withState($this->state($message), $now));
                $this->live->refreshRules($device->systemId, $connection->run, $this->text($message['game'] ?? null));
                return [];
            case 'result':
                $result = $this->result($message);
                $this->store->saveConnection(
                    $device->id,
                    $result === null ? $connection->withSeen($now) : $connection->withResult($result, $now),
                );
                return [];
            case 'reply':
                // The caller of the command waits for it.
                $reply = AgentReply::fromMessage($message);
                if ($reply !== null) {
                    $this->commands->saveReply($reply);
                }
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [];
            case 'liveEvent':
                return $this->handleLiveEvents($device, [$message]);
            case 'packs':
                try {
                    $this->packs?->packs((int) $device->systemId, $message);
                } catch (Throwable $e) {
                    // The packs are extra: the rest of the agent's batch and its replies must not be lost with them.
                    ($this->logger ?? Telemetry::logger(LOG_DIR, 'agent'))->error('Failed to record the packs.', ['exception' => $e]);
                }
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [];
            case 'error':
            case 'pong':
                // Counted as a sign of life.
                $this->store->saveConnection($device->id, $connection->withSeen($now));
                return [];
            default:
                // A message of an unknown type is skipped, so a newer agent does not break this LAC.
                return [];
        }
    }

    /**
     * The live events of one body go to the intake together: one read and one write of the game state.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function handleLiveEvents(Device $device, array $messages): array {
        $connection = $device->systemId === null ? null : $this->store->connection($device->id);
        if ($device->systemId === null || $connection === null) {
            return [$this->error(AgentErrorCode::INVALID, 'Send hello first.')];
        }
        $events = [];
        foreach ($messages as $message) {
            $event = LiveEvent::fromMessage($message);
            if ($event !== null) {
                $events[] = $event;
            }
        }
        $this->live->accept($device->systemId, $connection->run, $events);
        $this->store->saveConnection($device->id, $connection->withSeen($this->clock->now()));
        return [];
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function hello(Device $device, array $message): array {
        $version = $message['v'] ?? null;
        if ($version !== self::PROTOCOL_VERSION) {
            return $this->error(AgentErrorCode::UNSUPPORTED_VERSION, 'This LAC speaks protocol version 0.');
        }
        $system = $message['system'] ?? null;
        $known = $device->systemId === null ? null : $this->systems->find($device->systemId);
        if (
            $known === null
            || ! is_string($system)
            || ! in_array(mb_strtolower($system), array_map(mb_strtolower(...), $known->identifiers()), true)
        ) {
            return $this->error(AgentErrorCode::INVALID, 'This token does not belong to that system.');
        }

        // A new session never gets the commands of the old one: a stale `start` must not be replayed, and a long poll
        // of the old session is woken and ends empty. LAC's own timeout of a command covers the one that was waiting.
        $old = $this->store->connection($device->id);
        if ($old !== null) {
            $this->commands->release($device->id, $old->session);
        }

        $now = $this->clock->now();
        $session = 's-' . bin2hex(random_bytes(6));
        $capabilities = [];
        foreach ((array) ($message['capabilities'] ?? []) as $capability) {
            if (is_string($capability) && count($capabilities) < 20) {
                $capabilities[] = mb_substr($capability, 0, 40);
            }
        }
        $this->store->saveConnection(
            $device->id,
            new AgentConnection(
                $session,
                $this->text($message['agent'] ?? null) ?? '',
                $this->text($message['machine'] ?? null) ?? '',
                $this->text($message['run'] ?? null) ?? '',
                $this->text($message['console'] ?? null) ?? '',
                $capabilities,
                $now,
                $now,
            ),
        );

        return [
            'type'             => 'welcome',
            'session'          => $session,
            'v'                => self::PROTOCOL_VERSION,
            'time'             => $this->time($now),
            'heartbeatSeconds' => $this->heartbeatSeconds,
        ];
    }

    /**
     * @param array<string, mixed> $message
     * @return array{at?: string, console: string, download?: string, phase?: string, game?: string, source?: string, consoleVersion?: string, queue?: array{pending?: int, rejected?: int}}
     */
    private function state(array $message): array {
        $console = is_string($message['console'] ?? null) ? $message['console'] : 'UNKNOWN';
        $state = ['console' => in_array($console, self::CONSOLE_STATES, true) ? $console : 'UNKNOWN'];
        if (($at = $this->text($message['at'] ?? null)) !== null) {
            $state['at'] = $at;
        }
        if (is_string($message['phase'] ?? null) && in_array($message['phase'], self::PHASES, true)) {
            $state['phase'] = $message['phase'];
        }
        if (in_array($message['download'] ?? null, ['running', 'question'], true)) {
            $state['download'] = $message['download'];
        }
        foreach (['game', 'source', 'consoleVersion'] as $field) {
            if (($value = $this->text($message[$field] ?? null)) !== null) {
                $state[$field] = $value;
            }
        }
        if (is_array($message['queue'] ?? null)) {
            $queue = [];
            foreach (['pending', 'rejected'] as $field) {
                if (is_int($message['queue'][$field] ?? null)) {
                    $queue[$field] = max(0, $message['queue'][$field]);
                }
            }
            $state['queue'] = $queue;
        }
        return $state;
    }

    /**
     * @param array<string, mixed> $message
     * @return array{at?: string, file: string, hash: string, status: string, error?: string}|null
     */
    private function result(array $message): ?array {
        $file = $this->text($message['file'] ?? null);
        $hash = $this->text($message['hash'] ?? null);
        $status = $message['status'] ?? null;
        if ($file === null || $hash === null || ! is_string($status) || ! in_array($status, self::RESULT_STATUSES, true)) {
            return null;
        }
        $result = ['file' => $file, 'hash' => $hash, 'status' => $status];
        if (($at = $this->text($message['at'] ?? null)) !== null) {
            $result['at'] = $at;
        }
        if (($error = $this->text($message['error'] ?? null)) !== null) {
            $result['error'] = $error;
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function error(AgentErrorCode $code, string $message): array {
        return ['type' => 'error', 'code' => $code->value, 'message' => $message];
    }

    private function text(mixed $value): ?string {
        if ( ! is_string($value) || $value === '') {
            return null;
        }
        return mb_substr($value, 0, self::MAX_TEXT);
    }

    private function time(DateTimeImmutable $time): string {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
