<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\DataObjects\Import\ResultGameStatusState;
use App\Tools\ResultParsing\Evo5\ResultsParser as Evo5ResultsParser;
use App\Tools\ResultParsing\Evo6\ResultsParser as Evo6ResultsParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResultGameStatusReaderTest extends TestCase
{
    public function test_evo6_loaded_status_extraction(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content('EVO-6 MAXX', 'GAME{12,,20250208214146,20000101000000,3}#'),
        );

        $this->assertSame(ResultGameStatusState::LOADED, $status->state);
        $this->assertSame('evo6', $status->system);
        $this->assertSame(12, $status->fileNumber);
        $this->assertSame(3, $status->playerCount);
        $this->assertSame('20250208214146', $status->loadedAt?->format('YmdHis'));
        $this->assertNull($status->playStartedAt);
        $this->assertNull($status->playEndedAt);
        $this->assertNull($status->realEndedAt);
    }

    public function test_evo6_started_status_extraction(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content(
                'EVO-6 MAXX',
                'GAME{12,,20250208214146,20000101000000,3}#',
                'TIMING{10, 15, 5, 20250208214156,20000101000000,20000101000000}#',
            ),
        );

        $this->assertSame(ResultGameStatusState::STARTED, $status->state);
        $this->assertSame('20250208214156', $status->playStartedAt?->format('YmdHis'));
        $this->assertNull($status->playEndedAt);
        $this->assertNull($status->realEndedAt);
    }

    public function test_evo6_finished_status_extraction_with_six_timing_arguments(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content(
                'EVO-6 MAXX',
                'GAME{12,,20250208214146,20250208214447,3}#',
                'TIMING{10, 15, 5, 20250208214156,20250208214442,20250208214447}#',
            ),
        );

        $this->assertSame(ResultGameStatusState::FINISHED, $status->state);
        $this->assertSame('20250208214442', $status->playEndedAt?->format('YmdHis'));
        $this->assertSame('20250208214447', $status->realEndedAt?->format('YmdHis'));
        $this->assertSame('20250208214447', $status->importedAt?->format('YmdHis'));
    }

    public function test_evo6_finished_status_extraction_with_five_timing_arguments(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content(
                'EVO-6 MAXX',
                'GAME{12,,20250208214146,20250208214447,3}#',
                'TIMING{10, 15, 5, 20250208214156,20250208214442}#',
            ),
        );

        $this->assertSame(ResultGameStatusState::FINISHED, $status->state);
        $this->assertSame('20250208214442', $status->playEndedAt?->format('YmdHis'));
        $this->assertNull($status->realEndedAt);
    }

    public function test_evo6_file_with_every_date_empty_has_unset_clock(): void {
        $status = Evo6ResultsParser::readStatus(
            '0554.game',
            $this->content(
                'EVO-6 MAXX',
                'GAME{554,,20000101000000,20000101000000,0}#',
                'TIMING{20, 15, 10, 20000101000000,20000101000000,20000101000000}#',
            ),
        );

        $this->assertTrue($status->hasUnsetClock());
    }

    public function test_evo6_file_without_timing_and_empty_dates_has_unset_clock(): void {
        $status = Evo6ResultsParser::readStatus(
            '0554.game',
            $this->content('EVO-6 MAXX', 'GAME{554,,20000101000000,20000101000000,0}#'),
        );

        $this->assertTrue($status->hasUnsetClock());
    }

    public function test_evo6_loaded_game_does_not_have_unset_clock(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content(
                'EVO-6 MAXX',
                'GAME{12,,20250208214146,20000101000000,3}#',
                'TIMING{10, 15, 5, 20000101000000,20000101000000,20000101000000}#',
            ),
        );

        $this->assertFalse($status->hasUnsetClock());
    }

    public function test_evo6_file_with_only_the_load_date_empty_does_not_have_unset_clock(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content(
                'EVO-6 MAXX',
                'GAME{12,,20000101000000,20250208214447,3}#',
                'TIMING{10, 15, 5, 20250208214156,20250208214442,20250208214447}#',
            ),
        );

        $this->assertFalse($status->hasUnsetClock());
    }

    /**
     * @return iterable<string, array{class-string<Evo5ResultsParser|Evo6ResultsParser>, string, string, bool}>
     */
    public static function clockCases(): iterable {
        foreach ([Evo5ResultsParser::class => 'EVO-5 MAXX', Evo6ResultsParser::class => 'EVO-6 MAXX'] as $parser => $site) {
            $system = $parser === Evo5ResultsParser::class ? 'evo5' : 'evo6';
            yield $system . ' time of 2000-01-01 in every date' => [
                $parser,
                $site,
                "GAME{554,,20000101003015,20000101004500,4}#\r\nTIMING{20, 15, 10, 20000101003045,20000101004459,20000101004500}#",
                true,
            ];
            yield $system . ' load date a time of 2000-01-01, the rest empty' => [
                $parser,
                $site,
                "GAME{554,,20000101003015,20000101000000,4}#\r\nTIMING{20, 15, 10, 20000101000000,20000101000000,20000101000000}#",
                true,
            ];
            yield $system . ' loaded game with a real load date' => [
                $parser,
                $site,
                "GAME{554,,20261221101500,20000101000000,4}#\r\nTIMING{20, 15, 10, 20000101000000,20000101000000,20000101000000}#",
                false,
            ];
            yield $system . ' one real date among times of 2000-01-01' => [
                $parser,
                $site,
                "GAME{554,,20000101003015,20000101004500,4}#\r\nTIMING{20, 15, 10, 20261221101545,20000101000000,20000101000000}#",
                false,
            ];
            yield $system . ' the day after 2000-01-01 is a real date' => [
                $parser,
                $site,
                "GAME{554,,20000102000000,20000101000000,4}#",
                false,
            ];
        }
    }

    /**
     * @param class-string<Evo5ResultsParser|Evo6ResultsParser> $parser
     */
    #[DataProvider('clockCases')]
    public function test_unset_clock_is_every_date_empty_or_on_2000_01_01(
        string $parser,
        string $site,
        string $tags,
        bool $expected,
    ): void {
        $this->assertSame($expected, $parser::readStatus('0554.game', $this->content($site, $tags))->hasUnsetClock());
    }

    public function test_unparsable_file_does_not_have_unset_clock(): void {
        $this->assertFalse(Evo6ResultsParser::readStatus('0012.game', 'garbage')->hasUnsetClock());
    }

    public function test_evo5_status_extraction(): void {
        $status = Evo5ResultsParser::readStatus(
            '0012.game',
            $this->content(
                'EVO-5 MAXX',
                'GAME{12,,20250208214146,20250208214447,3}#',
                'TIMING{10, 15, 5, 20250208214156,20250208214442,20250208214447}#',
            ),
        );

        $this->assertSame(ResultGameStatusState::FINISHED, $status->state);
        $this->assertSame('evo5', $status->system);
        $this->assertSame(12, $status->fileNumber);
        $this->assertSame(3, $status->playerCount);
    }

    public function test_unknown_status_for_wrong_system(): void {
        $status = Evo6ResultsParser::readStatus(
            '0012.game',
            $this->content('EVO-5 MAXX', 'GAME{12,,20250208214146,20250208214447,3}#'),
        );

        $this->assertSame(ResultGameStatusState::UNKNOWN, $status->state);
    }

    private function content(string $site, string ...$lines): string {
        return implode("\r\n", [
            'SITE{Arena,1,' . $site . '}#',
            ...$lines,
        ]);
    }
}
