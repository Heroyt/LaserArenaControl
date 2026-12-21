<?php

declare(strict_types=1);

use App\Arena\Tables\Controllers\SettingsController;
use App\Arena\Tables\Controllers\TablesController;
use Lsr\Core\Routing\Router;

/** @var Router $this */

$this->group('settings/tables')
    ->get('', [SettingsController::class, 'tables'])->name('settings-tables')
    ->post('', [SettingsController::class, 'saveTables'])
    ->post('new', [SettingsController::class, 'addTable'])
    ->post('{id}/delete', [SettingsController::class, 'deleteTable'])
    ->delete('{id}', [SettingsController::class, 'deleteTable']);

$this->group('tables')
    ->get('', [TablesController::class, 'getAll'])
    ->get('{id}', [TablesController::class, 'get'])
    ->post('{id}/clean', [TablesController::class, 'cleanTable']);
