<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Lsr\Inertia\Factory\InertiaFactoryInterface;
use Lsr\Inertia\Services\Inertia;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Stamps every Inertia instance with the version of the Vue build, so a page open since before an update is loaded
 * again (409) instead of asking for files that are gone. The instances themselves come from the factory of
 * `lsr/inertia`, built with everything its `inertia:` configuration says (options, SSR).
 */
final readonly class VersionedInertiaFactory implements InertiaFactoryInterface
{
    public function __construct(
        private InertiaFactoryInterface $factory,
        private ViteBuild               $build,
    ) {
    }

    public function fromRequest(ServerRequestInterface $request): Inertia {
        $inertia = $this->factory->fromRequest($request);
        $inertia->version = $this->build->refresh();
        return $inertia;
    }
}
