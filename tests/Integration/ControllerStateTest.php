<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Competition\Models\Tournament;
use App\Core\App;
use App\Models\MusicMode;
use DateTimeImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\InProcessClient;
use Tests\Support\Pages\UsesPageWorld;

/**
 * Controllers are shared services and keep their template parameters between the requests of one worker
 * (`Lsr\Core\Controllers\Controller::init()` does not reset them): a page must not show what an earlier request left
 * there. Every test sends its requests to one controller instance.
 *
 * Needs an installed database without games, made for tests, and Redis; run with `composer test:integration`.
 */
final class ControllerStateTest extends TestCase
{
    use UsesPageWorld;

    private static function games(): array {
        return [
            'older'  => 'evo5-0504010-0086_archive-3-team-csgo',
            'latest' => 'evo5-0504011-0721_archive-2-solo-deathmach',
        ];
    }

    protected function tearDown(): void {
        // The pages remember the chosen system in the session, which later tests of this process share.
        App::getInstance()->session->delete('active_lg_system');
        parent::tearDown();
    }

    #[Test]
    public function the_results_page_shows_and_prints_the_latest_game_after_another_was_opened_or_imported(): void {
        $world = $this->world();

        $this->get('/results/' . $world->code('older'));
        $this->assertResultsOf($world->code('latest'), $this->get('/results'));

        $world->add(['newer' => 'evo5-0504013-0957_archive-3-team-zakladny']);
        $this->assertResultsOf($world->code('newer'), $this->get('/results'));
    }

    #[Test]
    public function a_settings_page_of_the_gate_loads_its_styles_once_however_often_it_is_opened(): void {
        $this->world();

        $first = $this->assets($this->get('/settings/gate'));

        self::assertStringContainsString('pages/gateSettings.css', implode(' ', $first));
        self::assertSame($first, $this->assets($this->get('/settings/gate')));
    }

    #[Test]
    public function the_new_game_page_loads_its_assets_once_however_often_it_is_opened(): void {
        $this->world();

        $first = $this->assets($this->get('/'));

        self::assertSame($first, $this->assets($this->get('/')));
    }

    #[Test]
    public function the_registration_form_does_not_show_what_somebody_else_typed(): void {
        $this->world();

        $rejected = InProcessClient::send(
            'POST',
            '/public/liga',
            (string) json_encode(['name' => 'Somebody Else', 'email' => 'somebody@example.com']),
        );
        self::assertSame(400, $rejected->getStatusCode());

        $form = $this->get('/public/liga');

        foreach (['name', 'email'] as $field) {
            $input = $form->querySelector('input[name=' . $field . ']');
            self::assertInstanceOf(Element::class, $input, $field);
            self::assertSame('', $input->getAttribute('value'), $field);
        }
    }

    #[Test]
    public function the_pages_of_a_tournament_game_list_each_music_once_and_leave_nothing_to_the_other_pages(): void {
        $this->world();
        $music = new MusicMode();
        $music->name = 'Page test calm';
        $music->fileName = 'page-test.mp3';
        self::assertTrue($music->save());
        DB::insert(Tournament::TABLE, ['name' => 'State test', 'format' => 'TEAM', 'start' => new DateTimeImmutable()]);
        $tournament = DB::getInsertId();
        DB::insert('tournament_games', ['id_tournament' => $tournament, 'start' => new DateTimeImmutable()]);
        $game = DB::getInsertId();
        foreach (['Red', 'Blue'] as $key => $name) {
            DB::insert('tournament_teams', ['id_tournament' => $tournament, 'name' => $name]);
            DB::insert('tournament_game_teams', ['id_game' => $game, 'key' => $key, 'id_team' => DB::getInsertId()]);
        }

        try {
            $info = '/tournament/' . $tournament;
            $before = $this->assets($this->get($info));

            $first = $this->musicIn($this->get($info . '/play'));
            $second = $this->musicIn($this->get($info . '/play'));

            self::assertNotSame('', $first);
            self::assertSame($first, $second);
            self::assertSame($before, $this->assets($this->get($info)));
        } finally {
            DB::delete(Tournament::TABLE, ['id_tournament = %i', $tournament]);
            DB::delete(MusicMode::TABLE, ['id_music = %i', $music->id]);
        }
    }

    /** The music groups a page offers, as they are in the page */
    private function musicIn(HTMLDocument $page): string {
        return trim((string) $page->querySelector('.music-groups-wrapper')?->innerHTML);
    }

    private function get(string $path): HTMLDocument {
        $response = InProcessClient::send('GET', $path, headers: ['X-Requested-With' => null, 'Accept' => 'text/html']);
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . substr($body, 0, 2000));
        return HTMLDocument::createFromString($body, LIBXML_NOERROR);
    }

    /** @return list<string> The scripts and styles the page loads */
    private function assets(HTMLDocument $page): array {
        $assets = [];
        foreach ($page->querySelectorAll('script[src], link[rel=stylesheet]') as $asset) {
            assert($asset instanceof Element);
            $assets[] = explode('?', (string) ($asset->getAttribute('src') ?? $asset->getAttribute('href')))[0];
        }
        return $assets;
    }

    private function assertResultsOf(string $code, HTMLDocument $page): void {
        self::assertSame($code, $page->querySelector('#selectGame option[selected]')?->getAttribute('value'));
        $links = $page->querySelectorAll('a.print-btn');
        self::assertGreaterThan(0, $links->length);
        foreach ($links as $link) {
            assert($link instanceof Element);
            self::assertStringContainsString('/results/' . $code . '/print/', (string) $link->getAttribute('href'));
        }
        self::assertStringContainsString(
            '/results/' . $code . '/print/',
            (string) $page->querySelector('#print-iframe')?->getAttribute('src'),
        );
    }
}
