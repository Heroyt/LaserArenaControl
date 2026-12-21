<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Health\CheckResult;
use App\Services\Health\HealthProbe;
use App\Services\Health\HealthReport;
use Throwable;

/**
 * Runs the probes of everything the application needs to serve requests.
 *
 * Shared by the `/health` endpoint and the `app:smoke-test` command.
 */
final readonly class HealthCheck
{
    /**
     * @param list<HealthProbe> $probes
     */
    public function __construct(private array $probes) {
    }

    /**
     * Every probe runs, a failing one does not hide the others.
     *
     * @param HealthProbe ...$additional Probes that run after the standard ones (for example the slower smoke checks).
     */
    public function run(HealthProbe ...$additional): HealthReport {
        $results = [];
        foreach ([...$this->probes, ...$additional] as $probe) {
            $results[] = $this->runProbe($probe);
        }
        return new HealthReport($results);
    }

    private function runProbe(HealthProbe $probe): CheckResult {
        $start = hrtime(true);
        try {
            $probe->check();
            return new CheckResult($probe->name(), true, (hrtime(true) - $start) / 1e6);
        } catch (Throwable $e) {
            return new CheckResult(
                $probe->name(),
                false,
                (hrtime(true) - $start) / 1e6,
                $e::class . ': ' . $e->getMessage(),
            );
        }
    }
}
