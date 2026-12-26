<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\GameModels\Factory\GameModeFactory;
use App\GameModels\Game\Lasermaxx\Evo5\Game;
use DateTimeImmutable;
use Dom\Element;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Pages\PageProbe;
use Tests\Support\Pages\PageWorld;
use Tests\Support\Pages\UsesPageWorld;

/**
 * A game mode with variations on the new game pages and in the JSON the scripts read (`assets/js/game/game.ts`,
 * `updateModeVariations`, and `assets/js/pages/settings/modes.ts`).
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class ModeVariationsTest extends TestCase
{
    use UsesPageWorld {
        tearDownAfterClass as destroyWorld;
    }

    /** Team deathmatch of an installation */
    private const int MODE = 1;

    private const string AMMO = '{"name":"Page test ammo","public":true,"order":1,"id":9001}';

    private const string LIVES = '{"name":"Page test lives","public":false,"order":2,"id":9002}';

    private const string AMMO_VALUES = '[{"variation":' . self::AMMO . ',"value":"50","suffix":"-50B","order":1},'
        . '{"variation":' . self::AMMO . ',"value":"100","suffix":"-100B","order":2}]';

    private const string LIVES_VALUES = '[{"variation":' . self::LIVES . ',"value":"3","suffix":"-3L","order":1}]';

    private const string ALL = '{"9001":' . self::AMMO_VALUES . ',"9002":' . self::LIVES_VALUES . '}';

    private static bool $arranged = false;

    private static function games(): array {
        return [];
    }

    public static function tearDownAfterClass(): void {
        self::$arranged = false;
        self::destroyWorld();
    }

    protected function setUp(): void {
        parent::setUp();
        $world = $this->world();
        if ( ! self::$arranged) {
            $world->addModeVariations(self::MODE);
            self::$arranged = true;
        }
        PageWorld::idleArena();
    }

    protected function tearDown(): void {
        PageWorld::idleArena();
        parent::tearDown();
    }

    #[Test]
    public function the_public_new_game_page_holds_the_public_variations_of_its_modes(): void {
        $page = PageProbe::get('/public');

        self::assertSame(200, $page->status, $page->body);
        self::assertSame(
            '{"9001":' . self::AMMO_VALUES . '}',
            $this->attribute($page, '#game-mode-select option[value="1"]', 'data-variations'),
        );
        self::assertSame('[]', $this->attribute($page, '#game-mode-select option[value="2"]', 'data-variations'));
    }

    #[Test]
    public function the_staff_new_game_page_holds_every_variation_of_its_modes(): void {
        $page = PageProbe::get('/');

        self::assertSame(200, $page->status, $page->body);
        $script = $page->document->querySelector('script[data-page="app"]');
        self::assertInstanceOf(Element::class, $script);
        $data = json_decode((string) $script->textContent, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $modes = array_column($data['props']['modes'], 'variations', 'id');
        self::assertSame(
            [
                ['Page test ammo', [['suffix' => '-50B', 'label' => '50'], ['suffix' => '-100B', 'label' => '100']]],
                ['Page test lives', [['suffix' => '-3L', 'label' => '3']]],
            ],
            array_map(static fn (array $variation): array => [$variation['name'], $variation['values']], $modes[self::MODE]),
        );
        self::assertSame([], $modes[2]);
    }

    public static function loadedGameInfo(): Generator {
        yield 'the loaded game' => ['/api/game/loaded?system=evo5'];
        yield 'the game on the gate' => ['/api/game/gate?system=evo5'];
    }

    #[Test]
    #[DataProvider('loadedGameInfo')]
    public function the_api_tells_the_variations_of_the_mode_of_a_game(string $path): void {
        $mode = GameModeFactory::getById(self::MODE);
        self::assertNotNull($mode);
        self::assertCount(2, $mode->variations);
        $game = new Game();
        $game->fileTime = new DateTimeImmutable();
        $game->mode = $mode;
        Info::set('evo5-game-loaded', $game);
        Info::set('gate-game', $game);
        Info::set('gate-time', time());

        $page = PageProbe::get($path, ajax: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertSame(self::ALL, $this->json($page, 'mode', 'variations'));
    }

    #[Test]
    public function the_settings_of_a_mode_list_its_variations(): void {
        $page = PageProbe::get('/settings/modes/' . self::MODE . '/variations', ajax: true);

        self::assertSame(200, $page->status, $page->body);
        self::assertSame(self::ALL, $this->json($page, 'mode', 'variations'));
        self::assertSame(
            '{"9001":{"variation":' . self::AMMO . ',"values":' . self::AMMO_VALUES . '},'
            . '"9002":{"variation":' . self::LIVES . ',"values":' . self::LIVES_VALUES . '}}',
            $this->json($page, 'variations'),
        );
    }

    #[Test]
    public function the_settings_page_of_the_modes_is_shown(): void {
        $page = PageProbe::get('/settings/modes');

        self::assertSame(200, $page->status, $page->body);
        $data = json_decode(
            $this->attribute($page, '[data-mode*="1-TEAM-DEATHMACH"]', 'data-mode'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($data);
        self::assertSame(self::ALL, json_encode($data['variations'] ?? null, JSON_THROW_ON_ERROR));
    }

    private function attribute(PageProbe $page, string $selector, string $name): string {
        $element = $page->document->querySelector($selector);
        self::assertInstanceOf(Element::class, $element, $selector);
        return (string) $element->getAttribute($name);
    }

    /** One part of a JSON answer, encoded again */
    private function json(PageProbe $page, string ...$keys): string {
        $data = json_decode($page->body, false, flags: JSON_THROW_ON_ERROR);
        foreach ($keys as $key) {
            self::assertIsObject($data);
            self::assertObjectHasProperty($key, $data);
            $data = $data->$key;
        }
        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
