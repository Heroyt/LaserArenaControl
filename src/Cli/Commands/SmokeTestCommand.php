<?php

declare(strict_types=1);

namespace App\Cli\Commands;

use App\Cli\Colors;
use App\Cli\Enums\ForegroundColors;
use App\Services\Health\SmokeProbe;
use App\Services\HealthCheck;
use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Checks that a freshly started application works: the `/health` checks plus rendering a real page.
 */
class SmokeTestCommand extends Command
{
    public function __construct(
        private readonly HealthCheck $healthCheck,
        private readonly SmokeProbe  $smokeProbe,
    ) {
        parent::__construct('app:smoke-test');
    }

    #[Override]
    public static function getDefaultName(): ?string {
        return 'app:smoke-test';
    }

    #[Override]
    public static function getDefaultDescription(): ?string {
        return 'Check the database, Redis and rendering of a public page. Exits with 1 when any check fails.';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int {
        $report = $this->healthCheck->run($this->smokeProbe);

        foreach ($report->results as $result) {
            if ($result->ok) {
                $output->writeln(
                    sprintf(
                        '%s[ OK ]%s %s (%.0f ms)',
                        Colors::color(ForegroundColors::GREEN),
                        Colors::reset(),
                        $result->name,
                        $result->durationMs,
                    ),
                );
                continue;
            }
            $output->writeln(
                sprintf(
                    '%s[FAIL]%s %s (%.0f ms): %s',
                    Colors::color(ForegroundColors::RED),
                    Colors::reset(),
                    $result->name,
                    $result->durationMs,
                    $result->error ?? 'unknown error',
                ),
            );
        }

        return $report->isHealthy() ? self::SUCCESS : self::FAILURE;
    }
}
