<?php

declare(strict_types=1);

/** @noinspection PhpDynamicFieldDeclarationInspection */

namespace App\Http\Controllers;

use App\Exceptions\GameModeNotFoundException;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\Gate\Models\GateScreenModel;
use App\Http\Templates\NewGame\NewGameParams;
use App\Models\MusicMode;
use App\Packs\PackBoard;
use App\Services\FeatureConfig;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * @property NewGameParams $params
 */
class NewGame extends Controller
{
    use NewGameTrait {
        __construct as private constructBase;
    }

    protected string $title = 'Nová hra';

    public function __construct(
        FeatureConfig              $featureConfig,
        SessionInterface           $session,
        private readonly PackBoard $packs,
    ) {
        $this->constructBase($featureConfig, $session);
    }

    public function init(RequestInterface $request): void {
        parent::init($request);
        $this->baseInit($request);
    }

    /**
     * @param  Request  $request
     * @return ResponseInterface
     * @throws GameModeNotFoundException
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     * @throws ValidationException
     */
    public function show(Request $request): ResponseInterface {
        $this->initNewGameParams($request);
        $systemId = $this->params->system?->id;
        // The signs of the packs only for a system whose agent reports them: without it the page stays as it is.
        $this->params->packs = $systemId !== null && $this->packs->isReporting($systemId);
        $this->params->gameModes = $this->params->system ?
          GameModeFactory::getAll(['system' => $this->params->system])
          : [];
        $this->params->musicModes = MusicMode::getAll();
        $this->initMusicGroups();
        $this->params->addCss = ['pages/newGame.css'];

        /** @var string|null $game */
        $game = $request->getGet('game');

        $this->params->loadGame = ! empty($game) ? GameFactory::getByCode($game) : null;

        $gateActionScreens = GateScreenModel::query()->where('trigger_value IS NOT NULL')->get();
        $this->params->gateActions = [];
        foreach ($gateActionScreens as $gateActionScreen) {
            if ( ! empty($gateActionScreen->triggerValue)) {
                $this->params->gateActions[$gateActionScreen->triggerValue] = $gateActionScreen->triggerValue;
            }
        }

        foreach ($this->decorators as $decorator) {
            if ($decorator->decorates('show') && method_exists($decorator, 'decorateShow')) {
                $decorator->decorateShow();
            }
        }

        return $this->view('pages/new-game/index')
            // An HTTP date is GMT: a local time zone's name is read as GMT, and the page stays cached hours longer.
            ->withAddedHeader('Expires', gmdate('D, d M Y H:i:s', time() + 60) . ' GMT');
    }
}
