<?php

declare(strict_types=1);

namespace App\Core\Extensions;

use Lsr\Interfaces\ControllerInterface;

interface ControllerDecoratorInterface
{
    public function setController(ControllerInterface $controller): static;

    public function init(): void;

    public function decorates(string $method): bool;
}
