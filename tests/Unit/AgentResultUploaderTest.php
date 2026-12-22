<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\AgentSystem;
use App\Agent\Results\AgentResultUploader;
use App\Agent\Results\ResultFileChecker;
use App\Agent\Results\ResultImportDispatcher;
use App\CQRS\Commands\ImportResultFileCommand;
use App\DataObjects\Import\ImportResultFileCommandResult;
use App\DataObjects\Import\ResultFileImportState;
use App\DataObjects\Import\ResultFileImportStatus;
use App\Devices\Device;
use App\Devices\DeviceType;
use App\Services\ResultFileImportStateRepository;
use App\Services\ResultFileVersionFactory;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Tests\Support\Agent\FixedAgentSystems;

/**
 * What the upload endpoint refuses before anything touches the database. The accepted paths (state row, queue, import,
 * duplicates) are in `tests/Integration/AgentEndpointTest.php`.
 */
final class AgentResultUploaderTest extends TestCase
{
    private const string BODY = "SITE{EVO-6 MAXX}#\nGAME{...}#";

    private function uploader(bool $parserAccepts = true): AgentResultUploader {
        return new AgentResultUploader(
            new FixedAgentSystems([3 => new AgentSystem(3, 'Písek', 'evo6', '')]),
            new class ($parserAccepts) implements ResultFileChecker {
                public function __construct(private readonly bool $accepts) {
                }

                public function accepts(string $systemType, string $fileName, string $content): bool {
                    return $this->accepts;
                }
            },
            new ResultFileVersionFactory(),
            new ResultFileImportStateRepository(),
            new class implements ResultImportDispatcher {
                public function queue(ImportResultFileCommand $command): void {
                    throw new LogicException('Nothing may be queued.');
                }

                public function runNow(ImportResultFileCommand $command): ImportResultFileCommandResult {
                    throw new LogicException('Nothing may be imported.');
                }
            },
            new MockClock('2026-12-22 10:00:00'),
            new NullLogger(),
        );
    }

    private function device(?int $systemId = 3): Device {
        return new Device(1, DeviceType::AGENT, 'Písek', $systemId, new DateTimeImmutable());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function refusals(): iterable {
        yield 'not a game file' => ['0259.txt', self::BODY, 400];
        yield 'a path in the name' => ['../0259.game', self::BODY, 400];
        yield 'the load input' => ['0000.game', self::BODY, 400];
        yield 'empty body' => ['0259.game', '', 400];
        yield 'a console error file' => ['0259_error-2.game', self::BODY, 422];
        yield 'too large' => ['0259.game', str_repeat('x', AgentResultUploader::MAX_BYTES + 1), 413];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_file_that_cannot_be_a_result_is_refused_for_good(string $name, string $body, int $status): void {
        $outcome = $this->uploader()->upload($this->device(), $name, null, $body);

        self::assertSame($status, $outcome->status);
        self::assertSame('refused', $outcome->body['status']);
    }

    #[Test]
    public function a_body_that_differs_from_the_agents_hash_is_retried_not_refused(): void {
        $outcome = $this->uploader()->upload($this->device(), '0259.game', str_repeat('0', 64), self::BODY);

        self::assertSame(412, $outcome->status);
    }

    #[Test]
    public function a_file_the_parser_does_not_read_is_refused_with_422(): void {
        $outcome = $this->uploader(parserAccepts: false)->upload($this->device(), '0259_error-2.game', null, self::BODY);

        self::assertSame(422, $outcome->status);
    }

    #[Test]
    public function a_device_without_a_system_gets_nothing(): void {
        $outcome = $this->uploader()->upload($this->device(null), '0259.game', null, self::BODY);

        self::assertSame(403, $outcome->status);
    }

    /**
     * @return iterable<string, array{ResultFileImportStatus, string, int, bool}>
     */
    public static function inFlight(): iterable {
        yield 'imported, long ago' => [ResultFileImportStatus::IMPORTED, 'same', 86400, true];
        yield 'skipped (an empty game is skipped after it ended the running game)' => [ResultFileImportStatus::SKIPPED, 'same', 86400, true];
        yield 'queued a minute ago' => [ResultFileImportStatus::QUEUED, 'same', 60, true];
        yield 'queued so long ago that the job is lost' => [ResultFileImportStatus::QUEUED, 'same', 600, false];
        yield 'processing a minute ago' => [ResultFileImportStatus::PROCESSING, 'same', 60, true];
        yield 'processing, never finished' => [ResultFileImportStatus::PROCESSING, 'same', 600, false];
        yield 'failed' => [ResultFileImportStatus::FAILED, 'same', 1, false];
        yield 'other content under the same name' => [ResultFileImportStatus::IMPORTED, 'other', 1, false];
    }

    #[Test]
    #[DataProvider('inFlight')]
    public function a_known_hash_is_not_imported_again_unless_the_import_got_lost(
        ResultFileImportStatus $status,
        string                 $content,
        int                    $ageSeconds,
        bool                   $known,
    ): void {
        $now = new DateTimeImmutable('2026-12-22 10:00:00');
        $at = $now->modify('-' . $ageSeconds . ' seconds');
        $state = new ResultFileImportState(
            1,
            '/results/0259.game',
            sha1('/results/0259.game'),
            'evo6',
            0,
            10,
            $content === 'same' ? 'abc' : 'def',
            'v1',
            $status,
            0,
            queuedAt: $at,
            processingStartedAt: $at,
        );

        self::assertSame($known, AgentResultUploader::isKnown($state, 'abc', $now));
    }
}
