<?php

declare(strict_types=1);

namespace App\Packs;

use App\Devices\DeviceRegistry;
use App\GameModels\Vest;
use App\GameModels\VestType;
use DateTimeImmutable;
use Lsr\LaserLiga\Enums\VestStatus;
use Psr\Clock\ClockInterface;

/**
 * What the pages show of the packs of one system.
 */
readonly class PackBoard
{
    /** The counts of the overview. */
    private const string PERIOD = '-30 days';
    /** A notice about a game is news for this long. */
    private const string NOTICE = '-3 hours';

    public function __construct(
        private DeviceRegistry      $devices,
        private PackRepository      $repository,
        private PackSettings        $settings,
        private PackStatusEvaluator $evaluator,
        private ClockInterface      $clock,
    ) {
    }

    /**
     * Whether the pages of the system show anything of its packs: it has an agent, or one has told something before.
     * Lost results come from the result files and drop-outs from the live events; the battery levels only when the
     * agent can read them, so the pages work without them.
     */
    public function isReporting(int $systemId): bool {
        return $this->devices->agentForSystem($systemId) !== null || $this->repository->isReporting($systemId);
    }

    /**
     * @return list<PackRow> Worst first, then by number
     */
    public function rows(int $systemId): array {
        $now = $this->now();
        $since = $now->modify(self::PERIOD);
        // The longest look back of the two: read once for the facts and the column.
        $dropouts = $this->repository->dropoutGames($systemId, $now->modify(PackRepository::DROPOUT_WINDOW));
        $facts = $this->facts($systemId, $now, $dropouts);
        $thresholds = $this->settings->thresholds($systemId);
        $console = $this->repository->console($systemId);
        $history = $this->repository->levelHistory($systemId, $since);
        $lost = $this->repository->lostSince($systemId, $since);
        $repairs = $this->repository->lastRepairs($systemId);

        $rows = [];
        foreach ($this->vests($systemId) as $vest) {
            $number = (int) $vest->vestNum;
            $pack = $facts[$number] ?? new PackFacts();
            $repaired = $pack->repairedAt;
            $counts = static fn (DateTimeImmutable $at): bool => $repaired === null || $at > $repaired;
            $rows[] = new PackRow(
                $vest,
                $pack,
                // What the staff says about it counts over what the console says.
                $vest->status === VestStatus::BROKEN
                    ? new PackStatus(
                        PackSeverity::OUT,
                        [new PackReason(PackReason::MANUAL, PackSeverity::OUT, lang('Ručně označená jako nefunkční.', context: 'packs'), '')],
                    )
                    : $this->evaluator->evaluate($pack, $thresholds, $now),
                $history[$number] ?? [],
                count(array_filter($lost[$number] ?? [], $counts)),
                count(array_filter($dropouts, static fn (array $g): bool => $g['vest'] === $number && $g['at'] >= $since && $counts($g['at']))),
                $repairs[$number] ?? null,
                $console[$number] ?? null,
            );
        }
        $rank = [PackSeverity::BAD->value => 0, PackSeverity::CHECK->value => 1, PackSeverity::OUT->value => 2, PackSeverity::OK->value => 3];
        usort(
            $rows,
            static fn (PackRow $a, PackRow $b): int => [$rank[$a->status->severity->value], (int) $a->vest->vestNum]
                <=> [$rank[$b->status->severity->value], (int) $b->vest->vestNum],
        );
        return $rows;
    }

    /**
     * The signs of the new game page: the packs that need a look, and what the last game did.
     *
     * @return array{
     *     vests: array<int, array{severity: string, label: string, battery: bool, reasons: list<array{text: string, hint: string}>}>,
     *     notice: array{id: string, items: list<array{severity: string, text: string, hint: string}>}|null
     * }
     */
    public function signs(int $systemId): array {
        $now = $this->now();
        $facts = $this->facts($systemId, $now);
        $thresholds = $this->settings->thresholds($systemId);
        $vests = [];
        $names = [];
        foreach ($this->vests($systemId) as $vest) {
            $number = (int) $vest->vestNum;
            $names[$number] = $this->name($vest);
            // Marked as broken: the page shows that mark, and nothing about its battery.
            if ($vest->status === VestStatus::BROKEN) {
                continue;
            }
            $status = $this->evaluator->evaluate($facts[$number] ?? new PackFacts(), $thresholds, $now);
            if ($status->severity !== PackSeverity::OK) {
                $vests[$number] = [
                    'severity' => $status->severity->value,
                    'label'    => $names[$number],
                    'battery'  => $status->hasBatteryReason(),
                    'reasons'  => array_map(
                        static fn (PackReason $r): array => ['text' => $r->text, 'hint' => $r->hint],
                        $status->reasons,
                    ),
                ];
            }
        }
        return ['vests' => $vests, 'notice' => $this->notice($systemId, $facts, $thresholds, $names, $now)];
    }

    /**
     * @param array<int, PackFacts> $facts
     * @param array<int, string> $names
     * @return array{id: string, items: list<array{severity: string, text: string, hint: string}>}|null
     */
    private function notice(
        int               $systemId,
        array             $facts,
        PackThresholds    $thresholds,
        array             $names,
        DateTimeImmutable $now,
    ): ?array {
        $since = $now->modify(self::NOTICE);
        $items = [];
        $id = [];
        $game = $this->repository->lastGame($systemId);
        if ($game !== null && $game['playedAt'] >= $since) {
            $id[] = $game['code'];
            foreach ($game['lost'] as $vest) {
                $pack = $facts[$vest] ?? new PackFacts();
                // The staff repaired it since: the notice has nothing left to say.
                if ($pack->repairedAt !== null && $pack->repairedAt >= $game['playedAt']) {
                    continue;
                }
                // The cable only under the same condition as on the pack itself: again and again with a good battery.
                $cable = array_any(
                    $this->evaluator->evaluate($pack, $thresholds, $now)->reasons,
                    static fn (PackReason $r): bool => $r->kind === PackReason::REPEATED,
                );
                $items[] = [
                    'severity' => PackSeverity::BAD->value,
                    'text'     => sprintf(lang('%s neposlala výsledky.', context: 'packs'), $names[$vest] ?? $this->name(null, $vest)),
                    'hint'     => lang('Výsledky z této hry jsou ztracené.', context: 'packs') . ' ' . (
                        $cable
                            ? lang('Zkontrolujte kabel a kontakty baterie.', context: 'packs')
                            : lang('Před další hrou ji nabijte.', context: 'packs')
                    ),
                ];
            }
        }
        foreach ($facts as $vest => $pack) {
            $at = $pack->dropoutAt;
            if (
                $pack->dropouts > 0 && $at !== null && $at >= $since
                && ($pack->startedAt === null || $at >= $pack->startedAt->modify('-1 minute'))
                && ($pack->repairedAt === null || $at > $pack->repairedAt)
            ) {
                $id[] = $vest . '@' . $at->getTimestamp();
                $name = $names[$vest] ?? $this->name(null, $vest);
                $items[] = [
                    'severity' => PackSeverity::CHECK->value,
                    'text'     => $pack->dropouts === 1
                        ? sprintf(lang('%s se během hry vypnula (1×).', context: 'packs'), $name)
                        : sprintf(lang('%s se během hry opakovaně vypínala (%d×).', context: 'packs'), $name, $pack->dropouts),
                    'hint'     => lang('Zkontrolujte kontakty baterie, kabel a napájecí sadu.', context: 'packs'),
                ];
            }
        }
        return $items === [] ? null : ['id' => implode('|', $id), 'items' => $items];
    }

    /**
     * @param list<array{vest: int, count: int, at: DateTimeImmutable}>|null $dropoutGames
     * @return array<int, PackFacts>
     */
    private function facts(int $systemId, DateTimeImmutable $now, ?array $dropoutGames = null): array {
        return $this->repository->facts($systemId, $now, $this->settings->contactsReadAt($systemId), $dropoutGames);
    }

    /** "Vesta 6", "Zbraň 12". */
    public function name(?Vest $vest, ?int $number = null): string {
        return $vest?->type === VestType::GUN
            ? sprintf(lang('Zbraň %d', context: 'packs'), $number ?? (int) $vest->vestNum)
            : sprintf(lang('Vesta %d', context: 'packs'), $number ?? (int) $vest?->vestNum);
    }

    /**
     * @return Vest[]
     */
    private function vests(int $systemId): array {
        return Vest::query()->where('id_system = %i', $systemId)->orderBy('vest_num')->get();
    }

    private function now(): DateTimeImmutable {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
