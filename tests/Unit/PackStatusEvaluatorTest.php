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
        $facts = new PackFacts(level: 2, readAt: $this->at('21:40'), resultsAt: $this->at('21:40'), chargedAt: $this->at('22:00'));
        self::assertSame(PackSeverity::OK, $this->evaluate($facts)->severity);

        $next = new PackFacts(level: 2, readAt: $this->at('21:40'), resultsAt: $this->at('22:30'), chargedAt: $this->at('22:00'));
        self::assertSame(PackReason::EMPTY, $this->evaluate($next)->reasons[0]->kind);
    }

    #[Test]
    public function drop_outs_count_for_the_last_game_and_end_with_a_repair(): void {
        $dropped = new PackFacts(startedAt: $this->at('21:00'), dropouts: 20, dropoutAt: $this->at('21:08'));
        $status = $this->evaluate($dropped);
        self::assertSame(PackSeverity::CHECK, $status->severity);
        self::assertStringContainsString('20', $status->reasons[0]->text);
        self::assertFalse($status->hasBatteryReason());

        // A later game without any.
        $after = new PackFacts(startedAt: $this->at('21:30'), dropouts: 20, dropoutAt: $this->at('21:08'));
        self::assertSame(PackSeverity::OK, $this->evaluate($after)->severity);
        $repaired = new PackFacts(startedAt: $this->at('21:00'), dropouts: 20, dropoutAt: $this->at('21:08'), repairedAt: $this->at('21:30'));
        self::assertSame(PackSeverity::OK, $this->evaluate($repaired)->severity);
    }

    private function evaluate(PackFacts $facts): PackStatus {
        return new PackStatusEvaluator()->evaluate($facts, new PackThresholds(), $this->at('23:00'));
    }

    private function at(string $time): DateTimeImmutable {
        return new DateTimeImmutable('2026-12-23 ' . $time . ':00');
    }
}
