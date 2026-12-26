<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use App\Core\App;
use App\Core\BuildInfo;
use App\Core\Info;
use App\Http\Templates\Inertia\LanguageProps;
use App\Http\Templates\Inertia\MenuItemProps;
use App\Http\Templates\Inertia\NoticeProps;
use App\Http\Templates\Inertia\ShellProps;
use App\Http\Templates\Inertia\TimerProps;
use App\Services\EventService;
use App\Services\Mercure\MercureHub;
use Lsr\Core\Constants;
use Lsr\Core\Menu\MenuItem;
use Lsr\Dto\Notice;
use Lsr\Enums\NoticeType;
use Lsr\Interfaces\RequestInterface;

/**
 * Builds the shared props of the Vue pages from the current request. Nothing is kept between requests.
 */
final readonly class SharedProps
{
    public function __construct(
        private App        $app,
        private MercureHub $hub,
    ) {
    }

    /**
     * @param array<mixed> $errors The errors passed to the request (e.g. with a redirect)
     * @param array<mixed> $notices Its notices, strings or `{type?, title?, content}`
     * @param array<mixed> $flash The session's flash messages ({@see Notice})
     */
    public function create(RequestInterface $request, array $errors, array $notices, array $flash): ShellProps {
        $cookies = $request->getCookieParams();
        $translations = $this->app->translations;
        $current = $translations->getLangId();
        $languages = [];
        foreach ($translations->supportedLanguages as $id => $country) {
            $name = Constants::COUNTRIES[$country] ?? $country;
            $languages[] = new LanguageProps($id, $name, '/assets/flags/' . rawurlencode($name) . '.png', $id === $current);
        }
        $onIdle = (bool) Info::get('timer_on_inactive_screen', false);
        /** @var int|string $showAfter */
        $showAfter = Info::get('timer_show', 30);
        /** @var int|string $offset */
        $offset = Info::get('timer-offset', 0);

        return new ShellProps(
            appName  : $this->app->getAppName(),
            locale   : $translations->getLang(),
            theme    : ($cookies['mode'] ?? '') === 'dark' ? 'dark' : 'light',
            languages: $languages,
            menu     : array_map(self::menuItem(...), array_values(App::getMenu())),
            notices  : self::notices($errors, $notices, $flash),
            eventsUrl: $this->hub->subscribeUrl(EventService::TOPIC),
            timer    : new TimerProps((int) $offset, $onIdle ? (int) $showAfter : 30),
            version  : BuildInfo::label(),
        );
    }

    public static function menuItem(MenuItem $item): MenuItemProps {
        return new MenuItemProps(
            name    : $item->name,
            url     : $item->url,
            icon    : $item->icon,
            active  : $item->active,
            restart : str_contains($item->url, 'restart') || str_contains($item->url, 'reset'),
            children: array_map(self::menuItem(...), array_values($item->children)),
        );
    }

    /**
     * @param array<mixed> $errors
     * @param array<mixed> $notices
     * @param array<mixed> $flash
     * @return list<NoticeProps>
     */
    public static function notices(array $errors, array $notices, array $flash): array {
        $result = [];
        foreach ($errors as $error) {
            if (is_string($error)) {
                $result[] = new NoticeProps('danger', $error);
            }
        }
        foreach ($notices as $notice) {
            if (is_string($notice)) {
                $result[] = new NoticeProps('info', $notice);
            } elseif (is_array($notice) && is_string($notice['content'] ?? null)) {
                $type = $notice['type'] ?? 'info';
                $title = $notice['title'] ?? '';
                $result[] = new NoticeProps(
                    in_array($type, ['success', 'warning', 'danger'], true) ? $type : 'info',
                    $notice['content'],
                    is_string($title) ? $title : '',
                );
            }
        }
        foreach ($flash as $notice) {
            if ($notice instanceof Notice) {
                $type = match ($notice->type) {
                    NoticeType::SUCCESS => 'success',
                    NoticeType::WARNING => 'warning',
                    NoticeType::ERROR   => 'danger',
                    default             => 'info',
                };
                $result[] = new NoticeProps($type, $notice->message);
            }
        }
        return $result;
    }
}
