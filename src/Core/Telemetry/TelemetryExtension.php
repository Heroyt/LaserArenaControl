<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Lsr\Otel\Bridge\RoadRunner\PeriodicWorkerLifecycleHook;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;

/**
 * Puts {@see FlushingSchedulerHook} around the scheduler hook of `lsr/otel`, which registers it only when the export is
 * on.
 */
final class TelemetryExtension extends CompilerExtension
{
    public function beforeCompile(): void {
        $builder = $this->getContainerBuilder();
        if ( ! $builder->hasDefinition('otel.integration.scheduler')) {
            return;
        }
        $hook = $builder->getDefinition('otel.integration.scheduler');
        assert($hook instanceof ServiceDefinition);
        $hook->setFactory(FlushingSchedulerHook::class, [
            $hook->getCreator(),
            // Sends what waits at most every 10 s
            new Statement(PeriodicWorkerLifecycleHook::class, [new Reference('otel.lifecycle')]),
        ]);
    }
}
