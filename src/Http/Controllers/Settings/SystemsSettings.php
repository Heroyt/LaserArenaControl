<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Agent\AgentStatusReader;
use App\GameModels\Vest;
use App\Http\Requests\Settings\CreateSystemData;
use App\Http\Requests\Settings\SaveSystemsData;
use App\Http\Templates\Settings\SystemsSettingsParameters;
use App\Models\System;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Lsr\Core\Requests\Validation\RequestValidationMapper;
use Lsr\Orm\Exceptions\ModelNotFoundException;
use Lsr\Orm\Exceptions\ValidationException;
use Lsr\Serializer\Mapper;
use Psr\Http\Message\ResponseInterface;

class SystemsSettings extends Controller
{
    public function __construct(
        private readonly Mapper $mapper,
        private readonly AgentStatusReader $agentStatus,
    ) {
    }

    public function show(): ResponseInterface {
        $this->params = new SystemsSettingsParameters($this->params);

        $this->params->systems = System::getAll();
        foreach ($this->params->systems as $system) {
            /** @var int $systemId */
            $systemId = $system->id;
            $this->params->vests[$systemId] = [];
            $this->params->vestsGrid[$systemId] = [];
            $this->params->columnCounts[$systemId] = $system->columnCount;
            $this->params->rowCounts[$systemId] = $system->rowCount;
            $this->params->agentStatuses[$systemId] = $this->agentStatus->forSystem($systemId);
        }

        foreach (Vest::getAll() as $vest) {
            /** @var int $systemId */
            $systemId = $vest->system->id;
            $this->params->vests[$systemId][] = $vest;
            $row = max($vest->gridRow, 1);
            $col = max($vest->gridCol, 1);
            $this->params->vestsGrid[$systemId][$row] ??= [];

            // If duplicate, find first available column
            while (isset($this->params->vestsGrid[$systemId][$row][$col])) {
                $col++;
            }

            $this->params->columnCounts[$systemId] = max($this->params->columnCounts[$systemId], $col);
            $this->params->rowCounts[$systemId] = max($this->params->rowCounts[$systemId], $row);

            $this->params->vestsGrid[$systemId][$row][$col] = $vest;
        }

        return $this->view('pages/settings/systems');
    }

    public function create(Request $request): ResponseInterface {
        try {
            $data = new RequestValidationMapper($this->mapper)->setRequest($request)->mapBodyToObject(
                CreateSystemData::class,
            );
        } catch (ValidationException $e) {
            return $this->respond(
                new ErrorResponse(
                    lang('Chyba při validaci dat'),
                    ErrorType::VALIDATION,
                    $e->getMessage(),
                    exception: $e,
                ),
                400,
            );
        }

        $system = new System();
        $system->name = $data->name;
        $system->type = $data->type;

        if ( ! $system->save()) {
            return $this->respond(
                new ErrorResponse(lang('Chyba při ukládání systému'), ErrorType::DATABASE),
                500,
            );
        }

        // Create vests for system
        for ($i = 1; $i <= $data->vests; $i++) {
            $vest = new Vest();
            $vest->vestNum = (string) $i;
            $vest->system = $system;
            $vest->save();
        }

        $system::clearModelCache();
        Vest::clearModelCache();

        if ($request->isAjax()) {
            return $this->respond(new SuccessResponse(values: ['id' => $system->id]));
        }
        return $this->redirect('settings-systems');
    }

    public function save(Request $request): ResponseInterface {
        try {
            $data = new RequestValidationMapper($this->mapper)->setRequest($request)->mapBodyToObject(
                SaveSystemsData::class,
            );
        } catch (ValidationException $e) {
            return $this->respond(
                new ErrorResponse(
                    lang('Chyba při validaci dat'),
                    ErrorType::VALIDATION,
                    $e->getMessage(),
                    exception: $e,
                ),
                400,
            );
        }

        foreach ($data->systems as $id => $systemData) {
            try {
                $system = System::get((int) $id);
            } catch (ModelNotFoundException $e) {
                return $this->respond(
                    new ErrorResponse(
                        lang('Systém neexistuje'),
                        ErrorType::NOT_FOUND,
                        $e->getMessage(),
                        exception: $e,
                    ),
                    404,
                );
            }

            $system->name = $systemData->name;
            $system->type = $systemData->type;
            $system->systemIp = $systemData->ip;
            $system->resultsDir = $systemData->results_dir;
            $system->gameLoadDir = $systemData->load_dir;
            $system->musicDir = $systemData->music_dir;
            $system->default = $systemData->default;
            $system->active = $systemData->active;
            $system->columnCount = $systemData->columns;
            $system->rowCount = $systemData->rows;

            if ( ! $system->save()) {
                return $this->respond(
                    new ErrorResponse(lang('Chyba při ukládání systému'), ErrorType::DATABASE),
                    500,
                );
            }
            $system->clearCache();
        }

        foreach ($data->vests as $id => $vestData) {
            try {
                $vest = Vest::get($id);
            } catch (ModelNotFoundException $e) {
                return $this->respond(
                    new ErrorResponse(
                        lang('Vesta neexistuje'),
                        ErrorType::NOT_FOUND,
                        $e->getMessage(),
                        exception: $e,
                    ),
                    404,
                );
            }

            $vest->vestNum = $vestData->vest_num ?? $vest->vestNum;
            $vest->status = $vestData->status ?? $vest->status;
            $vest->info = $vestData->info ?? $vest->info;
            $vest->type = $vestData->type ?? $vest->type;
            $vest->gridCol = $vestData->col ?? $vest->gridCol;
            $vest->gridRow = $vestData->row ?? $vest->gridRow;

            if ( ! $vest->save()) {
                return $this->respond(
                    new ErrorResponse(lang('Chyba při ukládání vesty'), ErrorType::DATABASE),
                    500,
                );
            }
            $vest->clearCache();
        }

        if ($request->isAjax()) {
            return $this->respond(new SuccessResponse());
        }
        return $this->redirect('settings-systems');
    }

    public function addVests(System $system, Request $request): ResponseInterface {
        $count = (int) $request->getPost('count');

        $systemCount = Vest::getVestCount($system);
        $ids = [];

        for ($i = 1; $i <= $count; $i++) {
            $vest = new Vest();
            $vest->vestNum = (string) ($systemCount + $i);
            $vest->system = $system;
            $vest->save();
            $ids[] = $vest->id;
        }

        Vest::clearModelCache();

        if ($request->isAjax()) {
            return $this->respond(new SuccessResponse(values: ['ids' => $ids]));
        }
        return $this->redirect('settings-systems');
    }

    public function deleteVest(Vest $vest, Request $request): ResponseInterface {
        $vest->delete();
        Vest::clearModelCache();

        if ($request->isAjax()) {
            return $this->respond(new SuccessResponse());
        }
        return $this->redirect('settings-systems');
    }
}
