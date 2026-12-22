<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Cron\CronJob;
use DateTimeImmutable;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;

final class CronJobTest extends TestCase
{
    #[Test]
    public function a_failing_job_is_logged_counted_and_does_not_stop_the_scheduler(): void {
        $message = 'cron job failure ' . uniqid('', true);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::once())->method('add')->with('cron_job_error', 1, ['test_job']);
        $job = new readonly class ($metrics, $message) extends CronJob {
            public function __construct(Metrics $metrics, private string $message) {
                parent::__construct($metrics);
            }

            protected function metricLabel(): string {
                return 'test_job';
            }

            protected function execute(): void {
                throw new RuntimeException($this->message);
            }
        };

        $job->run(new SchedulerJobContext('failing', new DateTimeImmutable(), null));

        self::assertStringContainsString($message, (string) file_get_contents(LOG_DIR . 'cron-' . date('Y-m-d') . '.log'));
    }

    #[Test]
    public function a_metrics_failure_while_counting_the_error_does_not_stop_the_scheduler(): void {
        $metrics = $this->createStub(Metrics::class);
        $metrics->method('add')->willThrowException(new RuntimeException('metrics down'));
        $job = new readonly class ($metrics) extends CronJob {
            protected function metricLabel(): string {
                return 'test_job';
            }

            protected function execute(): void {
                throw new RuntimeException('job failed');
            }
        };

        $job->run(new SchedulerJobContext('failing', new DateTimeImmutable(), null));

        $log = (string) file_get_contents(LOG_DIR . 'cron-' . date('Y-m-d') . '.log');
        self::assertStringContainsString('metrics down', $log);
    }

    #[Test]
    public function a_job_that_succeeds_counts_no_error(): void {
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('add');
        $job = new readonly class ($metrics) extends CronJob {
            protected function metricLabel(): string {
                return 'test_job';
            }

            protected function execute(): void {
            }
        };

        $job->run(new SchedulerJobContext('fine', new DateTimeImmutable(), null));
    }
}
