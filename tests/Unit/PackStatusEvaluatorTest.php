<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Packs\PackFacts;
use App\Packs\PackReason;
use App\Packs\PackSeverity;
use App\Packs\PackStatus;
use App\Packs\PackStatusEvaluator;
use App\Packs\PackThresholds;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PackStatusEvaluatorTest extends TestCase
{
    /**
     * @return iterable<string, array{int, PackSeverity, string|null}>
     */
    public static function levels(): iterable {
        yield 'full' => [8, PackSeverity::OK, null];
        yield 'charge before a game' => [7, PackSeverity::CHECK, PackReason::LOW];
        yield 'console warns' => [4, PackSeverity::BAD, PackReason::EMPTY];
    }

    #[Test]
    #[DataProvider('levels')]
    public function the_level_warns_in_two_steps(int $level, PackSeverity $severity, ?string $kind): void {
        $status = $this->evaluate(new PackFacts(level: $level, readAt: $this->at('21:00')));

        self::assertSame($severity, $status->severity);
        self::assertSame($kind, $status->reasons[0]->kind ?? null);
    }

    #[Test]
    public function a_pack_that_sent_no_results_is_not_believed_its_level(): void {
        // Read after an earlier game, then a game without its results: the console keeps the old 8.
        $status = $this->evaluate(
            new PackFacts(level: 8, readAt: $this->at('20:00'), resultsAt: $this->at('20:00'), lostAt: $this->at('21:40')),
        );

        self::assertSame(PackSeverity::CHECK, $status->severity);
        self::assertSame(PackReason::LOST, $status->reasons[0]->kind);
        self::assertStringContainsString('8', $status->reasons[0]->text);

        // Its results of a later game make the level news again.
        $later = $this->evaluate(
            new PackFacts(level: 8, readAt: $this->at('20:00'), resultsAt: $this->at('22:00'), lostAt: $this->at('21:40')),
        );
        self::assertSame(PackSeverity::OK, $later->severity);
    }

    #[Test]
    public function charged_hides_the_battery_until_a_newer_value(): void {
        $charged = new PackFacts(level: 2, readAt: $this->at('20:00'), resultsAt: $this->at('22:00'), chargedAt: $this->at('21:00'));
        // A later game with results is no reading of the level: the pack stays as charged.
        self::assertSame(PackSeverity::OK, $this->evaluate($charged)->severity);

        $next = new PackFacts(level: 2, readAt: $this->at('22:10'), resultsAt: $this->at('22:00'), chargedAt: $this->at('21:00'));
        self::assertSame(PackReason::EMPTY, $this->evaluate($next)->reasons[0]->kind);
    }

    #[Test]
    public function a_later_reading_of_the_level_does_not_clear_a_lost_result(): void {
        // The pack that did not answer keeps its old level in the console: reading it proves nothing.
        $read = new PackFacts(level: 8, readAt: $this->at('22:00'), resultsAt: $this->at('20:00'), lostAt: $this->at('21:40'));
        self::assertSame(PackReason::LOST, $this->evaluate($read)->reasons[0]->kind);
        $heard = new PackFacts(level: 8, readAt: $this->at('22:00'), lostAt: $this->at('21:40'), lastContact: $this->at('21:50'));
        self::assertSame(PackSeverity::OK, $this->evaluate($heard)->severity);
        // Without a level, later results answer it as well.
        $later = new PackFacts(resultsAt: $this->at('22:00'), lostAt: $this->at('21:00'));
        self::assertSame(PackSeverity::OK, $this->evaluate($later)->severity);
    }

    #[Test]
    public function a_reading_older_than_the_last_loss_does_not_call_the_battery_good(): void {
        $stale = new PackFacts(level: 9, readAt: $this->at('20:00'), lostAt: $this->at('21:40'), lostCount: 3);
        self::assertSame(PackReason::LOST, $this->evaluate($stale)->reasons[0]->kind);
    }

    #[Test]
    public function drop_outs_count_for_the_last_game_and_end_with_a_repair(): void {
        $dropped = new PackFacts(startedAt: $this->at('21:00'), dropouts: 20, dropoutAt: $this->at('21:08'));
        $status = $this->evaluate($dropped);
        self::assertSame(PackSeverity::CHECK, $status->severity);
        self::assertStringContainsString('20', $status->reasons[0]->text);
        self::assertFalse($status->hasBatteryReason());

        // A later game without any.
        // The next game starts seconds after the last drop-out of the one before.
        $next = new PackFacts(startedAt: new DateTimeImmutable('2026-12-23 21:08:30'), dropouts: 2, dropoutAt: $this->at('21:08'));
        self::assertSame(PackSeverity::OK, $this->evaluate($next)->severity);
        $after = new PackFacts(startedAt: $this->at('21:30'), dropouts: 20, dropoutAt: $this->at('21:08'));
        self::assertSame(PackSeverity::OK, $this->evaluate($after)->severity);
        $repaired = new PackFacts(startedAt: $this->at('21:00'), dropouts: 20, dropoutAt: $this->at('21:08'), repairedAt: $this->at('21:30'));
        self::assertSame(PackSeverity::OK, $this->evaluate($repaired)->severity);
    }

    #[Test]
    public function results_lost_again_with_a_good_battery_point_at_the_cable(): void {
        $facts = new PackFacts(level: 9, readAt: $this->at('22:00'), lostAt: $this->at('21:40'), lostCount: 3);
        $status = $this->evaluate($facts);
        self::assertSame(PackReason::REPEATED, $status->reasons[0]->kind);
        self::assertFalse($status->hasBatteryReason(), 'Charging it does not answer this');
        $twice = new PackFacts(level: 9, readAt: $this->at('22:00'), lostCount: 2);
        self::assertSame(PackSeverity::OK, $this->evaluate($twice)->severity, 'Twice is not yet again and again');
        // With a low battery the battery stays the reason.
        $low = new PackFacts(level: 5, readAt: $this->at('20:00'), lostAt: $this->at('21:40'), lostCount: 3);
        self::assertSame(PackReason::LOST, $this->evaluate($low)->reasons[0]->kind);
    }

    #[Test]
    public function a_pack_not_heard_from_since_its_game_probably_lost_the_result(): void {
        $facts = static fn (string $contact, string $readAt): PackFacts => new PackFacts(
            playedAt: new DateTimeImmutable('2026-12-23 21:40:30'),
            lastContact: new DateTimeImmutable('2026-12-23 ' . $contact),
            contactReadAt: new DateTimeImmutable('2026-12-23 ' . $readAt),
        );
        self::assertSame(PackReason::SILENT, $this->evaluate($facts('21:20', '22:00'))->reasons[0]->kind);
        // Heard from at the end of the game (whole minutes), or read before the game ended: nothing to say.
        self::assertSame(PackSeverity::OK, $this->evaluate($facts('21:40', '22:00'))->severity);
        self::assertSame(PackSeverity::OK, $this->evaluate($facts('21:20', '21:30'))->severity);
    }

    private function evaluate(PackFacts $facts): PackStatus {
        return new PackStatusEvaluator()->evaluate($facts, new PackThresholds(), $this->at('23:00'));
    }

    private function at(string $time): DateTimeImmutable {
        return new DateTimeImmutable('2026-12-23 ' . $time . ':00');
    }
}
