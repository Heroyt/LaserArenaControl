<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Lsr\Core\Controllers\Controller;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\Inertia\Http\WithInertia;
use Nette\DI\Attributes\Inject;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

/**
 * The base of controllers of Vue pages: renders `assets/js/pages/<component>.vue` with the shared `shell` prop, in the
 * shell templates/inertia.latte. Their routes need `Lsr\Inertia\Middleware\InertiaMiddleware`.
 */
abstract class VuePageController extends Controller
{
    use WithInertia;

    #[Inject]
    public SharedProps $sharedProps;

    /**
     * @param non-empty-string $component
     * @param array<string,mixed> $props
     *
     * @throws ExceptionInterface
     * @throws TemplateDoesNotExistException
     */
    protected function vuePage(string $component, array $props = []): ResponseInterface {
        /** @var array<string,mixed> $params Set by Controller::init() */
        $params = $this->params;
        $uri = $this->request->getUri();
        $query = $uri->getQuery();
        $props['shell'] = $this->sharedProps->create(
            $this->request,
            (array) ($params['errors'] ?? []),
            (array) ($params['notices'] ?? []),
            (array) ($params['flashMessages'] ?? []),
        );
        // A relative address: behind a proxy the request's own may name another scheme or host than the browser's.
        return $this->inertia($component, $props, $uri->getPath() . ($query === '' ? '' : '?' . $query), 'inertia');
    }
}
