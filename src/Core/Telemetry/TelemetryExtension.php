<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use Lsr\Otel\Bridge\RoadRunner\PeriodicWorkerLifecycleHook;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Reference;
use Nette\DI\Definitions\ServiceDefinition;
use Nette\DI\Definitions\Statement;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;

/**
 * The application's part around `lsr/otel`. With the export on, the OTEL_* defaults and the exporters of the application
 * are registered before the providers ({@see Telemetry::resource()}) and {@see FlushingSchedulerHook} goes around the
 * scheduler hook. With the export off, the providers get an empty resource: detecting one costs every process start.
 */
final class TelemetryExtension extends CompilerExtension
{
    public function beforeCompile(): void {
        $builder = $this->getContainerBuilder();
        /** @var array{telemetry?: array{enabled?: bool}} $parameters */
        $parameters = $builder->parameters;
        $enabled = $parameters['telemetry']['enabled'] ?? false;
        // Every provider is built from the resource, so this is the first thing of the SDK a process creates. A setup
        // of the provider factory would not do: the factory is lazy and createResource() does not initialize it.
        $resource = $builder->getDefinition('otel.resource');
        assert($resource instanceof ServiceDefinition);
        $resource->setFactory($enabled ? [Telemetry::class, 'resource'] : [ResourceInfoFactory::class, 'emptyResource']);
        if ( ! $enabled) {
            return;
        }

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
