<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

/**
 * What every Vue page gets as its `shell` prop (assets/js/payload/types.ts mirrors it): only what the page shell needs.
 * (Inertia drops props named `app`, `page` or `request`.)
 */
final readonly class ShellProps
{
    /**
     * @param 'light'|'dark' $theme
     * @param list<LanguageProps> $languages
     * @param list<MenuItemProps> $menu
     * @param list<NoticeProps> $notices Shown once: errors, request notices and flash messages
     */
    public function __construct(
        public string     $appName,
        public string     $locale,
        public string     $theme,
        public array      $languages,
        public array      $menu,
        public array      $notices,
        public string     $eventsUrl,
        public TimerProps $timer,
    ) {
    }
}
