<?php

declare(strict_types=1);

namespace Tests\Support\Pages;

use App\Core\App;
use App\Gate\Models\GateScreenModel;
use App\Gate\Models\GateType;
use App\Gate\Screens\GateScreen;
use App\Gate\Settings\TimerSettings;
use Lsr\Db\DB;
use RuntimeException;
use Throwable;

/**
 * A gate of its own for every screen type, with that screen as its only one, so that the screen can be asked for in any
 * state of the arena at `/gate/{slug}`.
 */
final class GateTypes
{
    /** The screens of a tournament, asked for at `/tournament/{id}/gate/{slug}` */
    public const array TOURNAMENT_SCREENS = [
        'tournament.results',
        'tournament.games',
        'tournament.standings',
        'tournament.players',
    ];

    /** Every screen type of an arena */
    public const array SCREENS = [
        'vests',
        'timer',
        'image',
        'youtube',
        'music',
        'rtsp',
        'vest_gun_after_game',
        'game_status',
        'live_game',
        'idle.stats',
        'idle.stats_cameras',
        'idle.highlights',
        'idle.highlights_cameras',
        'idle.month.stats',
        'idle.month.top_players',
        'results',
        'results.hidden',
        'results.lasermaxx.rankable',
        'results.lasermaxx.csgo',
        'results.lasermaxx.zakladny',
        'results.lasermaxx.100naboju',
        'results.lasermaxx.survival',
    ];

    /** @var list<int> */
    private array $ids = [];

    /** @param list<string> $screens */
    public static function create(array $screens = self::SCREENS): self {
        $types = new self();
        try {
            $types->add($screens);
        } catch (Throwable $e) {
            $types->destroy();
            throw $e;
        }
        return $types;
    }

    /** @param list<string> $screens */
    private function add(array $screens): void {
        foreach ($screens as $key) {
            $gate = new GateType();
            $gate->name = 'Page test ' . $key;
            $gate->slug = self::slug($key);
            if ( ! $gate->save() || $gate->id === null) {
                throw new RuntimeException('Cannot save the gate of ' . $key);
            }
            $this->ids[] = $gate->id;
            $model = GateScreenModel::createFromScreen(self::screen($key));
            // A timer without screens cannot be shown; with one child it always shows that one.
            if ($key === 'timer') {
                $child = GateScreenModel::createFromScreen(self::screen('idle.stats'));
                $model->setSettings(new TimerSettings([$child], 60));
            }
            $model->gate = $gate;
            if ( ! $model->save()) {
                throw new RuntimeException('Cannot save the screen ' . $key);
            }
        }
    }

    public static function slug(string $key): string {
        return 'page-test-' . str_replace(['.', '_'], '-', $key);
    }

    public function destroy(): void {
        foreach ($this->ids as $id) {
            DB::delete(GateScreenModel::TABLE, ['id_gate = %i', $id]);
            DB::delete(GateType::TABLE, ['id_gate = %i', $id]);
        }
    }

    private static function screen(string $key): GateScreen {
        $screen = App::getService((str_starts_with($key, 'tournament.') ? 'gate.' : 'gate.screens.') . $key);
        if ( ! $screen instanceof GateScreen) {
            throw new RuntimeException('No gate screen ' . $key);
        }
        return $screen;
    }
}
