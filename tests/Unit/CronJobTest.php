<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Cron\CronJob;
use DateTimeImmutable;
use Lsr\Scheduler\SchedulerJobContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CronJobTest extends TestCase
{
    #[Test]
    public function a_failing_job_is_logged_and_does_not_stop_the_scheduler(): void {
        $message = 'cron job failure ' . uniqid('', true);
        $job = new readonly class ($message) extends CronJob {
            public function __construct(private string $message) {
            }

            protected function execute(): void {
                throw new RuntimeException($this->message);
            }
        };

        $job->run(new SchedulerJobContext('failing', new DateTimeImmutable(), null));

        self::assertStringContainsString($message, (string) file_get_contents(LOG_DIR . 'cron-' . date('Y-m-d') . '.log'));
    }
}
