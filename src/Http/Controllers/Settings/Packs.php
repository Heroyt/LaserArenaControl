<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\GameModels\Vest;
use App\Http\Inertia\VuePageController;
use App\Http\Templates\Inertia\PackRowProps;
use App\Models\System;
use App\Packs\PackBoard;
use App\Packs\PackReason;
use App\Packs\PackRepository;
use App\Packs\PackRow;
use App\Packs\PackSettings;
use App\Packs\PackSeverity;
use App\Packs\PackThresholds;
use App\Services\EventService;
use DateTimeImmutable;
use Exception;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\LaserLiga\Enums\VestStatus;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Serializer\Exception\ExceptionInterface;

/**
 * The overview of the packs of each system whose agent reports them, and what the staff did about one.
 */
class Packs extends VuePageController
{
    /** The order of the overview's rows. */
    private const array RANK = ['bad' => 0, 'check' => 1, 'out' => 2, 'playable' => 3, 'ok' => 4];

    /** What a repair can have been about. */
    public const array PARTS = ['battery', 'cable', 'radio', 'sensors', 'gun', 'other'];

    protected string $title = 'Stav vest';

    public function __construct(
        private readonly PackBoard      $board,
        private readonly PackRepository $repository,
        private readonly PackSettings   $settings,
        private readonly ClockInterface $clock,
        private readonly EventService   $events,
    ) {
    }

    /**
     * @throws TemplateDoesNotExistException
     * @throws ExceptionInterface
     */
    public function show(Request $request): ResponseInterface {
        $reporting = [];
        foreach (System::getActive() as $system) {
            if ($system->id !== null && $this->board->isReporting($system->id)) {
                $reporting[$system->id] = $system;
            }
        }
        $selected = $request->getGet('system');
        $system = is_numeric($selected) ? ($reporting[(int) $selected] ?? null) : null;
        $system ??= array_values($reporting)[0] ?? null;

        $id = $system === null ? null : (int) $system->id;
        $thresholds = $id === null ? null : $this->settings->thresholds($id);
        $rows = $id === null ? [] : $this->board->rows($id);
        $packs = array_map(fn (PackRow $row): PackRowProps => $this->row($row, (int) $thresholds?->empty), $rows);
        // Worst first, as the board gives them; "playable" is this overview's own state, between what needs a look and
        // what is fine.
        usort(
            $packs,
            static fn (PackRowProps $a, PackRowProps $b): int => [self::RANK[$a->severity], $a->num] <=> [self::RANK[$b->severity], $b->num],
        );
        return $this->vuePage('settings/Packs', [
            'systems'        => array_values(array_map(
                static fn (System $s): array => ['id' => (int) $s->id, 'name' => $s->name],
                $reporting,
            )),
            'system'         => $id,
            'rows'           => $packs,
            'contacts'       => array_any($rows, static fn (PackRow $row): bool => ($row->console['lastContact'] ?? null) !== null),
            'contactsReadAt' => $id === null ? null : $this->settings->contactsReadAt($id)?->format('j. n. Y G:i'),
            'thresholds'     => $thresholds === null ? null : [
                'charge'  => $thresholds->charge,
                'empty'   => $this->settings->ownEmptyLevel(),
                'console' => $this->settings->consoleLevel((int) $id) ?? PackThresholds::DEFAULT_EMPTY,
            ],
            'today'          => $this->clock->now()->format('Y-m-d'),
        ]);
    }

    private function row(PackRow $row, int $empty): PackRowProps {
        $console = $row->console ?? [];
        $service = [];
        foreach ([
            'batteryDate'  => lang('Baterie', context: 'packs'),
            'cableDate'    => lang('Kabel', context: 'packs'),
            'assemblyDate' => lang('Napájecí sada', context: 'packs'),
        ] as $key => $label) {
            $date = $console[$key] ?? null;
            if ($date !== null) {
                $service[] = $label . ' ' . $date->format('j. n. Y');
            }
        }
        // The staff's "playable" shows where the pack itself has nothing to say; a finding leads over it.
        $playable = $row->vest->status === VestStatus::PLAYABLE && $row->status->severity === PackSeverity::OK;
        return new PackRowProps(
            id           : (int) $row->vest->id,
            num          : (int) $row->vest->vestNum,
            type         : $row->vest->type->value,
            severity     : $playable ? 'playable' : $row->status->severity->value,
            // The page's own catalog names "playable".
            severityLabel: $playable ? '' : $row->status->severity->label(),
            reasons      : array_map(
                static fn (PackReason $r): array => ['text' => $r->text, 'hint' => $r->hint],
                $row->status->reasons,
            ),
            info         : (string) $row->vest->info,
            status       : $row->vest->status->value,
            level        : $row->facts->level,
            empty        : $row->facts->level !== null && $row->facts->level <= $empty,
            history      : $row->history,
            lost         : $row->lost,
            dropouts     : $row->dropoutGames,
            lastContact  : ($console['lastContact'] ?? null)?->format('j. n. G:i'),
            repair       : $row->repair === null ? null : [
                'date'  => $row->repair['at']->format('j. n. Y'),
                'parts' => implode(', ', array_map(
                    self::partLabel(...),
                    $row->repair['parts'] === '' ? [] : explode(',', $row->repair['parts']),
                )),
                'note'  => $row->repair['note'],
            ],
            service      : $service,
            chargeable   : $row->status->hasBatteryReason(),
        );
    }

    private static function partLabel(string $part): string {
        return match ($part) {
            'battery' => lang('Baterie', context: 'packs'),
            'cable'   => lang('Kabel / nabíjení', context: 'packs'),
            'radio'   => lang('Anténa / rádio', context: 'packs'),
            'sensors' => lang('Senzory', context: 'packs'),
            'gun'     => lang('Zbraň / optika', context: 'packs'),
            default   => lang('Jiné', context: 'packs'),
        };
    }

    public function levels(Request $request): ResponseInterface {
        $charge = $request->getPost('charge');
        $empty = $request->getPost('empty');
        if (is_numeric($charge)) {
            $this->settings->save((int) $charge, is_numeric($empty) ? (int) $empty : null);
        }
        return $this->done($request);
    }

    public function repaired(Vest $vest, Request $request): ResponseInterface {
        $posted = $request->getPost('parts', []);
        $parts = array_values(array_intersect(self::PARTS, is_array($posted) ? $posted : []));
        $note = $request->getPost('note', '');
        $day = $request->getPost('at', '');
        $now = DateTimeImmutable::createFromInterface($this->clock->now());
        $at = $now;
        if (is_string($day) && $day !== '' && $day < $now->format('Y-m-d')) {
            try {
                // A repair of an earlier day covers that whole day.
                $at = new DateTimeImmutable($day . ' 23:59:59');
            } catch (Exception) {
                // Not a date: the repair is of now.
            }
        }
        $this->repository->saveService(
            (int) $vest->system->id,
            (int) $vest->vestNum,
            'repaired',
            $at,
            implode(',', $parts),
            is_string($note) ? mb_substr(trim($note), 0, 500) : '',
        );
        return $this->done($request);
    }

    /** The pack was charged: its battery warning goes until the console has a newer value. */
    public function charged(Vest $vest, Request $request): ResponseInterface {
        $this->repository->saveService(
            (int) $vest->system->id,
            (int) $vest->vestNum,
            'charged',
            DateTimeImmutable::createFromInterface($this->clock->now()),
        );
        return $this->done($request);
    }

    /** A change by the staff: the other screens reload the overview, the page's own request gets its answer. */
    private function done(Request $request): ResponseInterface {
        $this->events->trigger('packs-changed', '');
        return $request->isAjax()
            ? $this->respond(new SuccessResponse())
            : $this->app->redirect('settings-packs', $request);
    }
}
