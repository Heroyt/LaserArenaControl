<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

use App\Core\BuildInfo;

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
     * @param string $version The running version as the Latte footer shows it ({@see BuildInfo::label()})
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
        public string     $version,
    ) {
    }
}
