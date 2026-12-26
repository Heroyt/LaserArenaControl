<?php

declare(strict_types=1);

namespace App\Core\Logging;

use Lsr\Logging\Logger;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\ServiceDefinition;

/**
 * Makes every file logger of the container, those of the packages too, a {@see MaskedLogger}.
 */
final class MaskedLoggerExtension extends CompilerExtension
{
    public function beforeCompile(): void {
        foreach ($this->getContainerBuilder()->getDefinitions() as $definition) {
            if ($definition instanceof ServiceDefinition && $definition->getFactory()->getEntity() === Logger::class) {
                $definition->setType(MaskedLogger::class)
                    ->setFactory(MaskedLogger::class, $definition->getFactory()->arguments);
            }
        }
    }
}
