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
    /** Every screen type of an arena (the tournament screens need a tournament) */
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

    public static function create(): self {
        $types = new self();
        try {
            $types->add();
        } catch (Throwable $e) {
            $types->destroy();
            throw $e;
        }
        return $types;
    }

    private function add(): void {
        foreach (self::SCREENS as $key) {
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
        $screen = App::getService('gate.screens.' . $key);
        if ( ! $screen instanceof GateScreen) {
            throw new RuntimeException('No gate screen ' . $key);
        }
        return $screen;
    }
}
