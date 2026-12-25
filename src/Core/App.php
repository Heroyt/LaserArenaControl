<?php

declare(strict_types=1);

namespace App\Core;

use Lsr\Caching\Cache;
use Lsr\Core\DataObjects\PageInfoDto;
use Lsr\Core\Menu\MenuBuilder;
use Lsr\Core\Routing\Exceptions\MethodNotAllowedException;
use Override;

class App extends \Lsr\Core\App
{
    /**
     * The layout puts the page info into every page, including the 405 error page, where resolving the route throws
     * the very exception the page reports.
     */
    #[Override]
    public function getPageInfo(): PageInfoDto {
        try {
            return parent::getPageInfo();
        } catch (MethodNotAllowedException) {
            $request = $this->getRequest();
            return new PageInfoDto($request->getType(), null, $request->getPath(), $request->getAttributes());
        }
    }

    /**
     * The `?v=` of asset URLs: a new image changes it, and so does the number in `config.ini` that the cache settings
     * increment.
     */
    #[Override]
    public function getCacheVersion(): int {
        return parent::getCacheVersion() + (BuildInfo::current()?->cacheVersion() ?? 0);
    }

    public static function getMenu(string $type = 'menu'): array {
        /** @var Cache $cache */
        $cache = self::getService('cache');
        $uri = self::getInstance()->getRequest()->getUri();
        $host = $uri->getScheme() . '_' . $uri->getHost() . ':' . $uri->getPort();
        return $cache->load(
            'menu.' . $type . '.items.' . self::getInstance()->translations->getLang() . '.' . $host,
            function () use ($type) {
                /** @var MenuBuilder $menuBuilder */
                $menuBuilder = self::getService('menu.builder');
                return $menuBuilder->getMenu($type);
            },
            [
                'tags'   => ['core', 'core.menu'],
                'expire' => '30 days',
            ],
        );
    }

    /**
     * @return non-empty-string
     */
    public static function getShortLanguageCode(): string {
        /** @phpstan-ignore return.type */
        return self::getInstance()->translations->getLang();
    }
}
