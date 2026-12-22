<?php

declare(strict_types=1);

namespace App\Arena\Tables\Services;

use App\Core\Extensions\MenuExtensionInterface;

class MenuExtension implements MenuExtensionInterface
{
    /**
     * @inheritDoc
     */
    public function extend(array &$menu): void {
        if ( ! isset($menu['settings'])) {
            return;
        }
        $menu['settings']['children'][] = [
            'name' => lang('Tables'),
            'route' => 'settings-tables',
        ];
    }
}
