<?php

declare(strict_types=1);

namespace App\Arena\Tables\Services;

use App\Arena\Tables\Models\Table;
use App\Core\Extensions\ControllerDecoratorInterface;
use App\Http\Controllers\NewGame;
use Lsr\Interfaces\ControllerInterface;

class NewGameDecorator implements ControllerDecoratorInterface
{
    /** @var NewGame */
    private ControllerInterface $controller;

    public function setController(ControllerInterface $controller): static {
        $this->controller = $controller;
        return $this;
    }

    public function init(): void {

    }

    public function decorates(string $method): bool {
        return match ($method) {
            'show' => true,
            default => false,
        };
    }

    /** The tables of the page's plan and select, by number then name. */
    public function decorateShow(): void {
        $this->controller->params->tables = Table::getAll();
        usort($this->controller->params->tables, static function (Table $tableA, Table $tableB) {
            if (is_numeric($tableA->name) && is_numeric($tableB->name)) {
                return (int)$tableA->name - (int)$tableB->name;
            }
            return strcmp($tableA->name, $tableB->name);
        });
    }
}
