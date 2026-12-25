<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\GameModels\Vest;
use App\Models\System;
use App\Packs\PackBoard;
use App\Packs\PackRepository;
use App\Packs\PackSettings;
use DateTimeImmutable;
use Exception;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The overview of the packs of each system whose agent reports them, and what the staff did about one.
 */
class Packs extends Controller
{
    /** What a repair can have been about. */
    public const array PARTS = ['battery', 'cable', 'radio', 'sensors', 'gun', 'other'];

    protected string $title = 'Stav vest';

    public function __construct(
        private readonly PackBoard      $board,
        private readonly PackRepository $repository,
        private readonly PackSettings   $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws TemplateDoesNotExistException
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

        $this->params['systems'] = $reporting;
        $this->params['system'] = $system;
        $this->params['board'] = $this->board;
        $this->params['rows'] = $system === null ? [] : $this->board->rows((int) $system->id);
        $this->params['thresholds'] = $system === null ? null : $this->settings->thresholds((int) $system->id);
        $this->params['ownEmpty'] = $this->settings->ownEmptyLevel();
        $this->params['consoleLevel'] = $system === null ? null : $this->settings->consoleLevel((int) $system->id);
        $this->params['today'] = $this->clock->now()->format('Y-m-d');
        $this->params['contactsReadAt'] = $system === null ? null : $this->settings->contactsReadAt((int) $system->id);
        $this->params['addCss'] = ['pages/packs.css'];

        return $this->view('pages/settings/packs');
    }

    public function levels(Request $request): ResponseInterface {
        $charge = $request->getPost('charge');
        $empty = $request->getPost('empty');
        if (is_numeric($charge)) {
            $this->settings->save((int) $charge, is_numeric($empty) ? (int) $empty : null);
        }
        return $this->app->redirect('settings-packs', $request);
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
        return $this->app->redirect('settings-packs', $request);
    }

    /** The pack was charged: its battery warning goes until the console has a newer value. */
    public function charged(Vest $vest, Request $request): ResponseInterface {
        $this->repository->saveService(
            (int) $vest->system->id,
            (int) $vest->vestNum,
            'charged',
            DateTimeImmutable::createFromInterface($this->clock->now()),
        );
        if ($request->isAjax()) {
            return $this->respond(new SuccessResponse());
        }
        return $this->app->redirect('settings-packs', $request);
    }
}
