<?php

declare(strict_types=1);

namespace App\Core\Extensions;

interface MenuExtensionInterface
{
    /**
     * @param  array<string|int, array{
     *     name:string,
     *     icon?:string,
     *     order?:int,
     *     route?:string,
     *     path?: string[],
     *     children?:array<array{
     *         name:string,
     *         order?:int,
     *         route?:string,
     *         path?: string[],
     *     }>
     * }>  $menu
     * @return void
     */
    public function extend(array &$menu): void;
}
