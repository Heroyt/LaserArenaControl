<?php

declare(strict_types=1);

namespace App\Packs;

use DateTimeImmutable;

/**
 * What the facts about a pack mean. Pure: no database, no clock of its own.
 *
 * - A pack that did not send its results keeps its old level in the console, so that level is shown as the last known one
 *   and not believed: a later reading of it does not answer the lost result.
 * - "Charged" hides the battery reasons until the console has a newer value or a newer lost result.
 * - "Repaired" hides what happened before it.
 * - Drop-outs count for the last game the pack played.
 */
final readonly class PackStatusEvaluator
{
    /** This many games without results in 30 days are "again and again". */
    public const int REPEATED_LOSSES = 3;

    public function evaluate(PackFacts $facts, PackThresholds $thresholds, DateTimeImmutable $now): PackStatus {
        $reasons = [];
        $battery = $this->repeated($facts, $thresholds)
            ?? $this->battery($facts, $thresholds, $now)
            ?? $this->silent($facts, $now);
        if ($battery !== null) {
            $reasons[] = $battery;
        }
        if (
            $facts->dropouts > 0 && $facts->dropoutAt !== null
            // A later game without drop-outs: they are over. The drop-outs of a game come after its start.
            && ($facts->startedAt === null || $facts->dropoutAt >= $facts->startedAt->modify('-1 minute'))
            && ($facts->repairedAt === null || $facts->dropoutAt > $facts->repairedAt)
        ) {
            $reasons[] = new PackReason(
                PackReason::DROPOUTS,
                PackSeverity::CHECK,
                $facts->dropouts === 1
                    ? lang('Během hry se vypnula (1×).', context: 'packs')
                    : sprintf(lang('Během hry se opakovaně vypínala (%d×).', context: 'packs'), $facts->dropouts),
                lang('Zkontrolujte kontakty baterie, kabel a napájecí sadu.', context: 'packs'),
            );
        }

        $severity = PackSeverity::OK;
        foreach ($reasons as $reason) {
            $severity = $severity->worse($reason->severity);
        }
        return new PackStatus($severity, $reasons);
    }

    private function battery(PackFacts $facts, PackThresholds $thresholds, DateTimeImmutable $now): ?PackReason {
        // A pack that did not answer keeps its old level in the console, so a reading does not answer a lost result:
        // only later results do, or a later contact with the pack.
        $lost = $facts->lostAt !== null
            && ($facts->repairedAt === null || $facts->lostAt > $facts->repairedAt)
            && ($facts->chargedAt === null || $facts->lostAt > $facts->chargedAt)
            && ($facts->resultsAt === null || $facts->lostAt > $facts->resultsAt)
            && ($facts->lastContact === null || $facts->lostAt >= $facts->lastContact);
        $knownAt = $lost ? $facts->lostAt : $facts->levelAt();
        if ($knownAt === null || ($facts->chargedAt !== null && $facts->chargedAt >= $knownAt)) {
            return null;
        }
        $empty = $facts->level !== null && $facts->level <= $thresholds->empty;

        if ($lost) {
            return new PackReason(
                PackReason::LOST,
                $empty ? PackSeverity::BAD : PackSeverity::CHECK,
                $facts->level === null
                    ? sprintf(lang('Neposlala výsledky hry (%s).', context: 'packs'), $this->when($knownAt, $now))
                    : sprintf(lang('Neposlala výsledky (baterie naposledy %d z 9).', context: 'packs'), $facts->level),
                lang('Před další hrou ji nabijte.', context: 'packs'),
            );
        }
        if ($facts->level > $thresholds->charge && ! $empty) {
            return null;
        }
        // Read just after a game the pack sent results of: the level of that game.
        $source = $facts->resultsAt !== null && $facts->readAt >= $facts->resultsAt
            && $facts->resultsAt >= $facts->readAt?->modify('-15 minutes')
            ? sprintf(lang('po hře %s', context: 'packs'), $this->when($facts->resultsAt, $now))
            : $this->when($knownAt, $now);
        return new PackReason(
            $empty ? PackReason::EMPTY : PackReason::LOW,
            $empty ? PackSeverity::BAD : PackSeverity::CHECK,
            sprintf(lang('Baterie %d z 9 (%s).', context: 'packs'), $facts->level, $source),
            $empty
                ? lang('Před hrou ji nabijte, nebo vezměte jinou.', context: 'packs')
                : lang('Nabijte ji před hrou.', context: 'packs'),
        );
    }

    /** A pack that lost results again and again although its battery is good: a cable or a contact. */
    private function repeated(PackFacts $facts, PackThresholds $thresholds): ?PackReason {
        $levelAt = $facts->levelAt();
        if (
            $facts->lostCount < self::REPEATED_LOSSES || $facts->level === null || $facts->level <= $thresholds->charge
            // A level read before the last loss says nothing about the battery since.
            || $levelAt === null || ($facts->lostAt !== null && $levelAt < $facts->lostAt)
        ) {
            return null;
        }
        return new PackReason(
            PackReason::REPEATED,
            PackSeverity::CHECK,
            sprintf(lang('Neposlala výsledky %d× za 30 dní, přitom má baterii %d z 9.', context: 'packs'), $facts->lostCount, $facts->level),
            lang('Zkontrolujte kabel a kontakty baterie.', context: 'packs'),
        );
    }

    /**
     * The console asks every pack for its results after a game: one it has not heard from since the game's end probably
     * sent none. Only a reading made after that game can say it.
     */
    private function silent(PackFacts $facts, DateTimeImmutable $now): ?PackReason {
        $end = $facts->playedAt;
        if (
            $end === null || $facts->lastContact === null || $facts->contactReadAt === null
            || $facts->contactReadAt <= $end
            // The console's times are whole minutes.
            || $facts->lastContact >= $end->modify('-1 minute')
            || ($facts->repairedAt !== null && $facts->repairedAt > $end)
            || ($facts->chargedAt !== null && $facts->chargedAt > $end)
        ) {
            return null;
        }
        return new PackReason(
            PackReason::SILENT,
            PackSeverity::CHECK,
            sprintf(lang('Od poslední hry se neozvala (naposledy %s).', context: 'packs'), $this->when($facts->lastContact, $now)),
            lang('Zkontrolujte, jestli je nabitá a zapnutá.', context: 'packs'),
        );
    }

    /** "ve 21:40", on another day "23. 12. v 9:05". */
    public function when(DateTimeImmutable $time, DateTimeImmutable $now): string {
        // Czech "ve" before a number that is read starting with dv, tř or čt.
        $ve = in_array((int) $time->format('G'), [2, 3, 4, 12, 13, 14, 20, 21, 22, 23], true);
        $at = sprintf($ve ? lang('ve %s', context: 'packs.time') : lang('v %s', context: 'packs.time'), $time->format('G:i'));
        return $time->format('Y-m-d') === $now->format('Y-m-d') ? $at : $time->format('j. n.') . ' ' . $at;
    }
}
