<?php

declare(strict_types=1);

/**
 * `src/GameModels` is a pinned submodule that still names the extension contract by the namespace it had when it was
 * a separate module (`Traits/Expandable.php` asserts it at runtime). Remove with the submodule (LAC-30).
 */

use App\Core\Extensions\GameDataExtensionInterface;

class_alias(GameDataExtensionInterface::class, 'LAC\Modules\Core\GameDataExtensionInterface');
