<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

/** One item of the main menu, already filtered by the features and translated. */
final readonly class MenuItemProps
{
    /**
     * @param list<MenuItemProps> $children
     * @param bool $restart The link restarts a service: it is sent as a POST and answered in place
     */
    public function __construct(
        public string $name,
        public string $url,
        public string $icon,
        public bool   $active,
        public bool   $restart,
        public array  $children = [],
    ) {
    }
}
