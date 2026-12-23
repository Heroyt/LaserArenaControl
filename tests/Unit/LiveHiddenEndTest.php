<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\LiveUpdate;
use App\Gate\Screens\LiveGameScreen;
use App\Gate\Settings\LiveGameSettings;
use App\Http\Controllers\Api\LiveGame;
use App\Models\System;
use App\Models\SystemType;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Tests\Support\Agent\FixedLiveHiddenEnd;
use Tests\Support\Agent\FixedLiveRules;
use Tests\Support\Agent\FixedLiveSystemDirectory;
use Tests\Support\Agent\InMemoryLiveStateStore;
use Tests\Support\InProcessLiveEventPublisher;

/**
 * The hidden end of a game: from some minutes before its end the public sees the clock and the team names, nothing the
 * outcome can be told from. The staff sees everything.
 */
final class LiveHiddenEndTest extends TestCase
{
    private InMemoryLiveStateStore $store;
    private MockClock $clock;
    /** @var list<LiveUpdate> */
    private array $updates = [];
    private LiveEventIntake $intake;

    protected function setUp(): void {
        $this->store = new InMemoryLiveStateStore();
        $this->clock = new MockClock('2026-12-23 19:00:00', 'Europe/Prague');
        $publisher = new InProcessLiveEventPublisher();
        $publisher->listen(function (LiveUpdate $update): void {
            $this->updates[] = $update;
        });
        $this->intake = new LiveEventIntake(
            $this->store,
            $publisher,
            $this->clock,
            new LockFactory(new InMemoryStore()),
            new FixedLiveRules(FixedLiveRules::teams()),
            new FixedLiveHiddenEnd(2),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function feed(int $seq, string $event, array $data): void {
        $this->intake->accept(1, 'run', [new LiveEvent($seq, $event, $data, '2026-12-23T18:00:00.000Z', 1, '0007.game')]);
    }

    private function playing(?string $plannedEnd = '2026-12-23T19:15:00'): void {
        $this->feed(1, 'phase', ['phase' => 'playing', 'start' => '2026-12-23T19:00:00', 'plannedEnd' => $plannedEnd]);
        $this->feed(2, 'hit', ['t' => 5, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:00:05']);
    }

    private function games(int $minutes): LiveGames {
        return new LiveGames(
            $this->store,
            new FixedLiveSystemDirectory([1 => 'evo6']),
            $this->clock,
            hiddenEnd: new FixedLiveHiddenEnd($minutes),
        );
    }

    private function view(int $minutes = 2): LiveGameView {
        $view = $this->games($minutes)->forSystem(1, 'evo6');
        self::assertNotNull($view);
        return $view;
    }

    #[Test]
    public function the_end_is_hidden_from_the_very_second_the_set_time_remains(): void {
        $this->playing();

        $this->clock->modify('2026-12-23 19:12:59');
        self::assertFalse($this->view()->hidden);
        self::assertCount(4, $this->view()->players);

        $this->clock->modify('2026-12-23 19:13:00');
        $hidden = $this->view();
        self::assertTrue($hidden->hidden);
        self::assertSame([], $hidden->players);
        self::assertSame(0, $hidden->hits);
        self::assertSame(120, $hidden->remainingSeconds);
        // The teams by their number, not by who leads.
        self::assertSame([[0, 'Red', null], [1, 'Green', null]], array_map(
            static fn (array $team): array => [$team['team'], $team['name'], $team['score']],
            $hidden->teams,
        ));
    }

    #[Test]
    public function it_stays_hidden_after_the_end_until_the_results_take_over(): void {
        $this->playing();
        $this->feed(3, 'phase', ['phase' => 'over']);

        self::assertTrue($this->view()->hidden);
        $this->feed(4, 'phase', ['phase' => 'results']);
        self::assertTrue($this->view()->hidden);
    }

    /**
     * @return iterable<string, array{int, string|null}>
     */
    public static function nothingToHide(): iterable {
        yield 'switched off' => [0, '2026-12-23T19:15:00'];
        yield 'a game without a known remaining time' => [2, null];
    }

    #[Test]
    #[DataProvider('nothingToHide')]
    public function nothing_is_hidden_without_a_set_time_or_a_known_end(int $minutes, ?string $plannedEnd): void {
        $this->playing($plannedEnd);
        $this->clock->modify('2026-12-23 19:14:30');

        self::assertFalse($this->view($minutes)->hidden);
    }

    #[Test]
    public function a_shortened_game_follows_the_consoles_end(): void {
        $this->playing();
        $this->feed(3, 'phase', ['phase' => 'playing', 'plannedEnd' => '2026-12-23T19:05:00']);
        $this->clock->modify('2026-12-23 19:03:00');

        self::assertTrue($this->view()->hidden);
    }

    #[Test]
    public function the_public_api_gives_nothing_of_the_game_away_and_the_staff_sees_all(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:14:00');
        $controller = new LiveGame($this->store, $this->games(2));
        $system = new System();
        $system->id = 1;
        $system->name = 'Arena';
        $system->type = SystemType::EVO6;
        $ask = function (array $query) use ($controller, $system): array {
            $request = $this->createStub(Request::class);
            $request->method('getGet')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $query[$key] ?? $default,
            );
            new ReflectionProperty(Controller::class, 'request')->setValue($controller, $request);
            return json_decode((string) $controller->show($request, $system)->getBody(), true, 16, JSON_THROW_ON_ERROR);
        };

        // Asked again (a reload of the page) as hidden as the first time.
        foreach ([1, 2] as $ignored) {
            $public = $ask(['events' => '1', 'after' => '0']);
            self::assertTrue($public['view']['hidden']);
            self::assertSame([], $public['view']['players']);
            self::assertNull($public['game']);
            self::assertArrayNotHasKey('events', $public);
            self::assertStringNotContainsString('Charlie', json_encode($public, JSON_THROW_ON_ERROR));
        }

        $staff = $ask(['events' => '1', 'full' => '1']);
        self::assertFalse($staff['view']['hidden']);
        self::assertNotSame([], $staff['view']['players']);
        self::assertNotSame([], $staff['events']);
    }

    #[Test]
    public function the_hub_says_only_that_there_is_news(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:14:00');
        $this->feed(3, 'hit', ['t' => 840, 'shooter' => 3, 'target' => 1]);

        self::assertSame(3, $this->updates[1]->envelope()['event']['data']['shooter']);
        self::assertSame([], $this->updates[2]->envelope()['event']['data']);
    }

    #[Test]
    public function the_setting_of_the_screen_takes_whole_minutes(): void {
        $minutes = static function (array $form): int {
            $settings = LiveGameScreen::buildSettingsFromForm($form);
            self::assertInstanceOf(LiveGameSettings::class, $settings);
            return $settings->hiddenMinutes;
        };

        self::assertSame(1, $minutes([]));
        self::assertSame(0, $minutes(['hidden-minutes' => '0']));
        self::assertSame(3, $minutes(['hidden-minutes' => '3']));
        self::assertSame(0, $minutes(['hidden-minutes' => '-2']));
    }
}
