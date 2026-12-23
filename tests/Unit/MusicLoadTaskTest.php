<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Tasks\MusicLoadTask;
use App\Tasks\Payloads\MusicLoadPayload;
use App\Tools\GameLoading\LoaderInterface;
use Nette\DI\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Jobs\Queue\Driver;
use Spiral\RoadRunner\Jobs\Task\ReceivedTask;
use Spiral\RoadRunner\Jobs\Task\Type;
use Spiral\RoadRunner\Payload;
use Spiral\RoadRunner\WorkerInterface;

final class MusicLoadTaskTest extends TestCase
{
    private const string LOADER = 'test.musicLoader';

    /** A job that ran is acknowledged: a queue that keeps rejected jobs would copy the music again and again. */
    #[Test]
    public function loaded_music_acknowledges_the_job(): void {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects(self::once())->method('loadMusic')->with(3, 'upload/song.mp3', 'evo6', null);
        $answers = [];
        $worker = $this->createStub(WorkerInterface::class);
        $worker->method('respond')->willReturnCallback(static function (Payload $payload) use (&$answers): void {
            $answers[] = json_decode($payload->body, true, 512, JSON_THROW_ON_ERROR)['type'];
        });
        $task = new ReceivedTask($worker, 'id', Driver::Memory, 'tasks', 'task.musicLoad', 'tasks', '');

        $container = App::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $container->addService(self::LOADER, $loader);
        try {
            (new MusicLoadTask())->process($task, new MusicLoadPayload(3, 'upload/song.mp3', self::LOADER, 'evo6'));
        } finally {
            $container->removeService(self::LOADER);
        }

        self::assertSame([Type::ACK], $answers);
    }
}
