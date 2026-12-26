<?php

declare(strict_types=1);

namespace Tests\Support\HandEdits;

use Lsr\Roadrunner\Tasks\Serializers\TaskSerializerInterface;
use Lsr\Roadrunner\Tasks\TaskPayloadInterface;
use Lsr\Roadrunner\Tasks\TaskProducer;
use RuntimeException;
use Spiral\RoadRunner\Jobs\OptionsInterface;
use Spiral\RoadRunner\Jobs\Task\PreparedTask;
use Spiral\RoadRunner\Jobs\Task\PreparedTaskInterface;

/**
 * The job queue without RoadRunner: a pushed task waits here, serialized as it would travel to the jobs worker, until
 * the test runs it.
 */
final class RecordingTaskProducer extends TaskProducer
{
    /** @var list<array{string, string}> Dispatcher and serialized payload */
    private array $queued = [];

    public function __construct(private readonly TaskSerializerInterface $tasks) {
    }

    public function push(string $dispatcher, ?TaskPayloadInterface $payload, ?OptionsInterface $options = null): void {
        if ($payload === null) {
            throw new RuntimeException('A task without a payload: ' . $dispatcher);
        }
        $this->queued[] = [$dispatcher, (string) $this->tasks->serialize($payload)];
    }

    /** A task planned for the end of the request (print precache): nothing of an edit, it is not run */
    public function plan(string $dispatcher, ?TaskPayloadInterface $payload, ?OptionsInterface $options = null): PreparedTaskInterface {
        return new PreparedTask($dispatcher::getDiName(), '', $options);
    }

    public function dispatch(): void {
    }

    /** @return array{string, TaskPayloadInterface}|null The oldest waiting task */
    public function shift(): ?array {
        $task = array_shift($this->queued);
        if ($task === null) {
            return null;
        }
        $payload = $this->tasks->unserialize($task[1]);
        if ($payload === null) {
            throw new RuntimeException('A task cannot be read back: ' . $task[0]);
        }
        return [$task[0], $payload];
    }

    public function clear(): void {
        $this->queued = [];
    }
}
