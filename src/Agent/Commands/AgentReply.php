<?php

declare(strict_types=1);

namespace App\Agent\Commands;

/**
 * The agent's `reply` to a command: every command gets exactly one.
 */
final readonly class AgentReply
{
    public const array STATUSES = ['STANDBY', 'ARMED', 'PLAYING', 'DOWNLOAD', 'UNKNOWN'];

    /**
     * @param string|null $code `busy`, `unsupported`, `console`, `timeout`, `internal`, `invalid`: set when `ok` is false
     * @param string|null $status The console status (`STANDBY`, `ARMED`, `PLAYING`, `DOWNLOAD`, `UNKNOWN`)
     */
    public function __construct(
        public string  $id,
        public bool    $ok,
        public ?string $code = null,
        public ?string $message = null,
        public ?string $status = null,
    ) {
    }

    /**
     * @param array<string, mixed> $message A `reply` message
     */
    public static function fromMessage(array $message): ?self {
        $id = $message['id'] ?? null;
        $ok = $message['ok'] ?? null;
        if ( ! is_string($id) || $id === '' || strlen($id) > 64 || ! is_bool($ok)) {
            return null;
        }
        $text = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? mb_substr($value, 0, 300) : null;
        $status = $message['status'] ?? null;

        return new self(
            $id,
            $ok,
            $text($message['code'] ?? null),
            $text($message['message'] ?? null),
            is_string($status) && in_array($status, self::STATUSES, true) ? $status : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return ['id' => $this->id, 'ok' => $this->ok, 'code' => $this->code, 'message' => $this->message, 'status' => $this->status];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self {
        return self::fromMessage($data);
    }

    /**
     * The text `GameControl` shows for a failed command (`LMXController` answered with the console's own text).
     */
    public function failureText(): string {
        return trim(($this->code ?? 'error') . ($this->message === null ? '' : ': ' . $this->message));
    }
}
