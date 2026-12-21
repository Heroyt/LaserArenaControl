<?php

declare(strict_types=1);

/**
 * PHPStan only: `src/GameModels` (pinned submodule, removed in LAC-30) names the models of the former Tables and
 * Tournament modules by their old namespaces in `@property` tags. Nothing resolves them at runtime.
 */

use App\Arena\Tables\Models\Table;
use App\Competition\Models\Game;
use App\Competition\Models\Player;
use App\Competition\Models\Team;

class_alias(Table::class, 'LAC\Modules\Tables\Models\Table');
class_alias(Game::class, 'LAC\Modules\Tournament\Models\Game');
class_alias(Player::class, 'LAC\Modules\Tournament\Models\Player');
class_alias(Team::class, 'LAC\Modules\Tournament\Models\Team');
