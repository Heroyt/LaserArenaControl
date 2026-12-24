<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Agent\Live\LiveEvent;
use App\Agent\Live\LiveEventIntake;
use App\Agent\Live\LiveGames;
use App\Agent\Live\LiveGameState;
use App\Agent\Live\LiveGameView;
use App\Agent\Live\LiveHiddenEnd;
use App\Agent\Live\LiveStateStore;
use App\Agent\Live\LiveUpdate;
use App\Gate\Models\GateScreenModel;
use App\Gate\Screens\LiveGameScreen;
use App\Gate\Screens\TimerScreen;
use App\Gate\Settings\GateLiveHiddenEnd;
use App\Gate\Settings\LiveGameSettings;
use App\Gate\Settings\TimerSettings;
use App\Http\Controllers\Api\LiveGame;
use App\Models\System;
use App\Models\SystemType;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Lsr\Core\Templating\Latte;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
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
        $before = $this->view();
        self::assertFalse($before->hidden);

        $this->clock->modify('2026-12-23 19:13:00');
        $hidden = $this->view();
        self::assertTrue($hidden->hidden);
        self::assertSame(120, $hidden->remainingSeconds);
        self::assertTrue($hidden->frozen);
        self::assertSame([$before->players, $before->teams, $before->hits], [$hidden->players, $hidden->teams, $hidden->hits]);
    }

    #[Test]
    public function the_frozen_picture_takes_nothing_that_comes_after_it(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:12:59');
        $before = $this->view();

        $this->clock->modify('2026-12-23 19:13:10');
        $this->feed(3, 'hit', ['t' => 785, 'shooter' => 1, 'target' => 3, 'at' => '2026-12-23T19:13:05']);
        // A pack that uploads late brings a hit from before the hidden end: the picture stays as it was.
        $this->feed(4, 'hit', ['t' => 400, 'shooter' => 1, 'target' => 4, 'at' => '2026-12-23T19:06:40']);
        $this->feed(5, 'phase', ['phase' => 'over']);

        $hidden = $this->view();
        self::assertSame([$before->players, $before->teams, 1], [$hidden->players, $hidden->teams, $hidden->hits]);
        // The same after the state has been through the store's JSON.
        $state = $this->store->game(1, 'run', 1);
        self::assertNotNull($state);
        $json = json_encode($state->toArray(), JSON_THROW_ON_ERROR);
        $read = LiveGameState::fromArray(json_decode($json, true, 64, JSON_THROW_ON_ERROR));
        self::assertSame(1, LiveGameState::fromArray($read->frozen ?? [])->hits);
    }

    #[Test]
    public function the_frozen_picture_keeps_the_powers_it_had(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:12:50');
        $this->feed(3, 'power', ['vest' => 1, 'power' => 'spy', 'on' => true, 'at' => '2026-12-23T19:12:50+01:00']);

        // In the hidden end: the spy of the picture ends, another pack gets a shield.
        $this->clock->modify('2026-12-23 19:13:10');
        $this->feed(4, 'power', ['vest' => 1, 'power' => 'spy', 'on' => false, 'at' => '2026-12-23T19:13:10+01:00']);
        $this->feed(5, 'power', ['vest' => 3, 'power' => 'shield', 'on' => true, 'at' => '2026-12-23T19:13:10+01:00']);
        // A pickup told of late, from before the hidden end.
        $this->feed(6, 'power', ['vest' => 4, 'power' => 'unknown', 'on' => true, 'at' => '2026-12-23T19:12:55+01:00']);
        $this->clock->modify('2026-12-23 19:14:30');

        $hidden = $this->view();
        self::assertTrue($hidden->frozen);
        $powers = array_column($hidden->players, 'power', 'vest');
        self::assertIsArray($powers[1]);
        self::assertSame(['spy', '2026-12-23T19:12:50+01:00'], [$powers[1]['type'], $powers[1]['since']]);
        self::assertNull($powers[3]);
        self::assertNull($powers[4]);
    }

    #[Test]
    public function a_hidden_end_opened_again_takes_a_new_picture(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:13:10');
        $this->feed(3, 'hit', ['t' => 790, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:13:10']);
        // The end of the game moves: it shows itself again.
        $this->feed(4, 'phase', ['phase' => 'playing', 'start' => '2026-12-23T19:00:00', 'plannedEnd' => '2026-12-23T19:20:00']);
        $this->clock->modify('2026-12-23 19:17:00');
        $this->feed(5, 'hit', ['t' => 1020, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:17:00']);
        $this->clock->modify('2026-12-23 19:18:10');
        $this->feed(6, 'hit', ['t' => 1090, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:18:10']);

        $view = $this->view();
        self::assertSame([true, true, 3], [$view->hidden, $view->frozen, $view->hits]);
    }

    #[Test]
    public function a_state_stored_without_a_word_of_the_hidden_end_shows_nothing_of_it(): void {
        $this->playing();
        $system = $this->store->system(1);
        $stored = $this->store->game(1, 'run', 1)?->toArray();
        self::assertNotNull($system);
        self::assertNotNull($stored);
        unset($stored['frozen']);
        $this->store->commit($system, [LiveGameState::fromArray($stored)], []);

        $this->clock->modify('2026-12-23 19:13:10');
        $this->feed(3, 'hit', ['t' => 790, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:13:10']);
        $this->feed(4, 'hit', ['t' => 791, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:13:11']);

        $view = $this->view();
        self::assertSame([true, false, 0], [$view->hidden, $view->frozen, $view->hits]);
    }

    #[Test]
    public function the_hub_says_nothing_of_the_number_of_an_event_without_a_game_in_the_hidden_end(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:13:10');
        $this->updates = [];

        $this->intake->accept(1, 'run', [new LiveEvent(3, 'peers', ['peers' => []], '2026-12-23T18:13:10.000Z')]);

        self::assertSame(['data' => []], $this->updates[0]->envelope()['event']);
    }

    #[Test]
    public function no_event_of_a_game_falls_off_its_list_in_the_hidden_end(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:13:10');
        foreach (range(3, LiveStateStore::MAX_EVENTS_PER_GAME + 5) as $seq) {
            $this->feed($seq, 'hit', ['t' => 790, 'shooter' => 3, 'target' => 1, 'at' => '2026-12-23T19:13:10']);
        }

        self::assertSame(1, $this->store->events(1, 'run', 1)[0]->seq);
    }

    #[Test]
    public function a_game_first_heard_of_in_its_hidden_end_has_no_picture(): void {
        $this->clock->modify('2026-12-23 19:14:00');
        $this->playing();

        $view = $this->view();
        self::assertTrue($view->hidden);
        self::assertFalse($view->frozen);
        self::assertSame([], $view->players);
        self::assertSame(0, $view->hits);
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
    public function the_idle_console_after_a_game_does_not_open_the_end(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:15:00');
        foreach (['over', 'results', 'idle'] as $index => $phase) {
            $this->feed(3 + $index, 'phase', ['phase' => $phase]);
        }

        self::assertTrue($this->view()->hidden);
        self::assertSame([], $this->updates[array_key_last($this->updates)]->envelope()['event']['data']);
    }

    #[Test]
    public function an_agent_restarted_in_the_last_minute_knows_the_end_from_before(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:14:30');
        $this->intake->accept(1, 'again', [new LiveEvent(1, 'peers', ['peers' => []], '2026-12-23T18:14:30.000Z')]);
        $this->intake->accept(1, 'again', [
            new LiveEvent(2, 'phase', ['phase' => 'playing', 'reason' => 'joined-mid-game'], '2026-12-23T18:14:31.000Z', 1, partial: true),
        ]);

        $view = $this->view();
        self::assertSame(30, $view->remainingSeconds);
        self::assertTrue($view->hidden);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function firstAfterARestart(): iterable {
        yield 'a ranking' => ['ranking', ['ranking' => ['players' => []]]];
        yield 'a time checkpoint' => ['remaining', ['seconds' => 30]];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[Test]
    #[DataProvider('firstAfterARestart')]
    public function the_end_stays_hidden_before_the_restarted_agent_says_a_phase_or_a_hit(string $event, array $data): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:14:30');
        $this->intake->accept(1, 'again', [new LiveEvent(1, $event, $data, '2026-12-23T18:14:30.000Z', 1)]);

        self::assertTrue($this->view()->hidden);
    }

    #[Test]
    public function an_end_that_is_no_time_does_not_fail_the_batch(): void {
        $this->playing('soon');

        self::assertSame(1, $this->intake->accept(1, 'again', [new LiveEvent(1, 'hit', ['t' => 5], null, 1)]));
    }

    #[Test]
    public function reading_the_setting_leaves_the_shared_screen_as_it_is(): void {
        $stored = new GateScreenModel();
        $stored->screenSerialized = LiveGameScreen::getDiKey();
        $stored->setSettings(new LiveGameSettings(3));

        // Only the stored key is looked at: no screen service is fetched, so none gets this model's trigger.
        self::assertSame(3, GateLiveHiddenEnd::longest([$stored]));
        self::assertFalse(new ReflectionProperty(GateScreenModel::class, 'screen')->isInitialized($stored));
    }

    #[Test]
    public function a_game_whose_start_of_play_was_lost_ends_by_its_length(): void {
        $intake = new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            new FixedLiveRules(FixedLiveRules::teams(minutes: 15)),
        );
        $intake->accept(1, 'run', [new LiveEvent(1, 'phase', ['phase' => 'entry'], null, 1, '0007.game', '2026-12-23T19:00:00')]);
        $intake->accept(1, 'run', [new LiveEvent(3, 'hit', ['t' => 30, 'shooter' => 3, 'target' => 1], null, 1, '0007.game')]);

        $this->clock->modify('2026-12-23 19:13:00');
        self::assertTrue($this->view()->hidden);
        $this->clock->modify('2026-12-23 19:05:00');
        self::assertFalse($this->view()->hidden);
    }

    #[Test]
    public function hits_of_a_game_nothing_is_known_of_but_that_it_runs_stay_secret(): void {
        $this->feed(1, 'hit', ['t' => 30, 'shooter' => 3, 'target' => 1]);

        self::assertTrue($this->view()->hidden);
    }

    #[Test]
    public function a_setting_that_cannot_be_read_leaves_the_batch_to_be_sent_again(): void {
        $hiddenEnd = $this->createStub(LiveHiddenEnd::class);
        $hiddenEnd->method('minutes')->willThrowException(new RuntimeException('no database'));
        $intake = new LiveEventIntake(
            $this->store,
            new InProcessLiveEventPublisher(),
            $this->clock,
            new LockFactory(new InMemoryStore()),
            hiddenEnd: $hiddenEnd,
        );

        try {
            $intake->accept(1, 'run', [new LiveEvent(1, 'hit', ['t' => 1, 'shooter' => 3, 'target' => 1], null, 1)]);
            self::fail('The batch was taken');
        } catch (RuntimeException) {
            self::assertNull($this->store->system(1));
        }
    }

    #[Test]
    public function a_timer_child_stored_without_settings_still_shows_and_its_setting_counts(): void {
        $latte = $this->createStub(Latte::class);
        $live = new LiveGameScreen($latte, $this->games(1));
        $child = new GateScreenModel()->setScreen($live);
        $timer = new TimerScreen($latte);
        $timer->setSettings(new TimerSettings([$child]));

        $timer->run();
        self::assertSame(1, GateLiveHiddenEnd::longest([$child]));

        $child->setSettings(new LiveGameSettings(4));
        $rotating = new GateScreenModel()->setScreen($timer)->setSettings(new TimerSettings([$child]));
        self::assertSame(4, GateLiveHiddenEnd::longest([$rotating]));
        self::assertNull(GateLiveHiddenEnd::longest([]));
    }

    #[Test]
    public function the_public_api_gives_nothing_later_than_the_picture_and_the_staff_sees_all(): void {
        $this->playing();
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
        $this->clock->modify('2026-12-23 19:12:59');
        $before = $ask(['events' => '1', 'after' => '0']);

        $this->clock->modify('2026-12-23 19:14:00');
        $this->feed(3, 'hit', ['t' => 840, 'shooter' => 1, 'target' => 3, 'at' => '2026-12-23T19:14:00']);

        $public = $ask(['events' => '1', 'after' => '0']);
        self::assertTrue($public['view']['frozen']);
        self::assertSame($before['view']['players'], $public['view']['players']);
        self::assertSame($before['view']['teams'], $public['view']['teams']);
        self::assertSame($before['view']['hits'], $public['view']['hits']);
        self::assertSame($before['events'], $public['events']);
        self::assertSame($before['lastSeq'], $public['lastSeq']);
        self::assertSame($before['updatedAt'], $public['updatedAt']);
        self::assertSame($before['updatedAt'], $public['view']['updatedAt']);
        self::assertNull($public['game']);
        self::assertSame([null, null, null], [$public['lostEvents'], $public['dropped'], $public['merged']]);
        // Asked again, as by a reload of the page: the same.
        self::assertSame($public, $ask(['events' => '1', 'after' => '0']));
        self::assertSame([], $ask(['events' => '1', 'after' => (string) $public['lastSeq']])['events']);
        self::assertTrue($ask(['full' => '0'])['view']['hidden']);

        $staff = $ask(['events' => '1', 'full' => '1']);
        self::assertFalse($staff['view']['hidden']);
        self::assertSame(2, $staff['view']['hits']);
        self::assertCount(3, $staff['events']);
    }

    #[Test]
    public function the_hub_says_only_that_there_is_news(): void {
        $this->playing();
        $this->clock->modify('2026-12-23 19:14:00');
        $this->feed(3, 'hit', ['t' => 840, 'shooter' => 3, 'target' => 1]);

        self::assertSame(3, $this->updates[1]->envelope()['event']['data']['shooter']);
        self::assertSame(['data' => []], $this->updates[2]->envelope()['event']);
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
