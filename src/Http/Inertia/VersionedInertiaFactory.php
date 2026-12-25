<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Lsr\Inertia\Factory\InertiaFactory;
use Lsr\Inertia\Services\Inertia;
use Lsr\Interfaces\ViewFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Stamps every Inertia instance with the version of the Vue build, so a page open since before an update is loaded
 * again (409) instead of asking for files that are gone.
 */
final readonly class VersionedInertiaFactory extends InertiaFactory
{
    public function __construct(
        ResponseFactoryInterface $responseFactory,
        StreamFactoryInterface   $streamFactory,
        ViewFactoryInterface     $viewFactory,
        NormalizerInterface      $normalizer,
        private string           $manifest,
    ) {
        parent::__construct($responseFactory, $streamFactory, $viewFactory, $normalizer);
    }

    public function fromRequest(ServerRequestInterface $request): Inertia {
        $inertia = parent::fromRequest($request);
        $hash = is_file($this->manifest) ? hash_file('xxh128', $this->manifest) : false;
        $inertia->version = $hash === false ? null : $hash;
        return $inertia;
    }
}
