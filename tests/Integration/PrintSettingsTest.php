<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Info;
use App\GameModels\Game\PrintStyle;
use Lsr\Db\DB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Tests\Support\InProcessClient;

/**
 * `POST /settings/print` replaces all print styles, their date ranges and the default template in one transaction.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`.
 * The print styles, their dates and the default template are put back after each test.
 */
final class PrintSettingsTest extends TestCase
{
    private const string DATES_TABLE = PrintStyle::TABLE . '_dates';

    /** @var list<array<string,mixed>> */
    private array $styles = [];
    /** @var list<array<string,mixed>> */
    private array $dates = [];
    private ?string $defaultTemplate = null;

    protected function setUp(): void {
        $this->styles = array_map(static fn ($row) => $row->toArray(), DB::select(PrintStyle::TABLE, '*')->fetchAll(cache: false));
        $this->dates = array_map(static fn ($row) => $row->toArray(), DB::select(self::DATES_TABLE, '*')->fetchAll(cache: false));
        $this->defaultTemplate = DB::select(Info::TABLE, '[value]')
            ->where('[key] = %s', 'default_print_template')
            ->fetchSingle(false);
    }

    protected function tearDown(): void {
        DB::delete(PrintStyle::TABLE, ['1=1']);
        foreach ($this->styles as $row) {
            DB::insert(PrintStyle::TABLE, $row);
        }
        foreach ($this->dates as $row) {
            DB::insert(self::DATES_TABLE, $row);
        }
        if ($this->defaultTemplate === null) {
            DB::delete(Info::TABLE, ['[key] = %s', 'default_print_template']);
        } else {
            DB::replace(Info::TABLE, [['key' => 'default_print_template', 'value' => $this->defaultTemplate]]);
        }
    }

    #[Test]
    public function the_settings_are_saved_and_replace_the_previous_ones(): void {
        $response = self::post([
            'default-template' => 'tournament',
            'default-style'    => 7,
            'styles'           => [
                3 => self::style('Spring'),
                7 => self::style('Summer'),
            ],
            'dateRange'        => [
                ['style' => 7, 'dates' => '01.06.2026 - 31.08.2026'],
            ],
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['success' => true, 'errors' => []], self::json($response));

        $styles = DB::select(PrintStyle::TABLE, '[id_style], [name], [default]')
            ->orderBy('id_style')
            ->fetchPairs('id_style', 'name', false);
        self::assertSame([3 => 'Spring', 7 => 'Summer'], $styles);
        self::assertSame(
            [7],
            DB::select(PrintStyle::TABLE, '[id_style]')->where('[default] = 1')->fetchPairs(null, 'id_style', false),
        );
        self::assertSame(
            [7],
            DB::select(self::DATES_TABLE, '[id_style]')->fetchPairs(null, 'id_style', false),
        );
        self::assertSame(
            'tournament',
            igbinary_unserialize(
                DB::select(Info::TABLE, '[value]')->where('[key] = %s', 'default_print_template')->fetchSingle(false),
            ),
        );
    }

    #[Test]
    public function a_failure_leaves_the_previous_settings_untouched(): void {
        $stylesBefore = DB::select(PrintStyle::TABLE, '*')->orderBy('id_style')->fetchAll(cache: false);
        self::assertNotEmpty($stylesBefore, 'The installer seeds a default print style.');

        // The date range points to a style that is not sent: the foreign key fails after everything was replaced.
        $response = self::post([
            'default-template' => 'tournament',
            'default-style'    => 3,
            'styles'           => [3 => self::style('Spring')],
            'dateRange'        => [
                ['style' => 99, 'dates' => '01.06.2026 - 31.08.2026'],
            ],
        ]);

        self::assertSame(500, $response->getStatusCode());
        $body = self::json($response);
        self::assertFalse($body['success']);
        self::assertNotEmpty($body['errors']);

        self::assertEquals(
            $stylesBefore,
            DB::select(PrintStyle::TABLE, '*')->orderBy('id_style')->fetchAll(cache: false),
        );
        self::assertSame(
            $this->defaultTemplate,
            DB::select(Info::TABLE, '[value]')->where('[key] = %s', 'default_print_template')->fetchSingle(false),
        );
    }

    /**
     * @return array<string,string>
     */
    private static function style(string $name): array {
        return ['name' => $name, 'primary' => '#112233', 'dark' => '#223344', 'light' => '#334455'];
    }

    /**
     * @param array<string,mixed> $data
     */
    private static function post(array $data): ResponseInterface {
        return InProcessClient::send('POST', '/settings/print', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string,mixed>
     */
    private static function json(ResponseInterface $response): array {
        $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
}
