<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Exceptions\GameModeNotFoundException;
use App\Exceptions\NoActiveSystemsException;
use App\GameModels\Factory\GameFactory;
use App\GameModels\Factory\GameModeFactory;
use App\Http\Controllers\NewGameTrait;
use App\Http\Templates\NewGame\NewGameParams;
use App\Models\MusicMode;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Lsr\Interfaces\RequestInterface;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * @property NewGameParams $params
 */
class NewGame extends Controller
{
    use NewGameTrait;

    protected string $title = 'Nová hra';

    public function init(RequestInterface $request): void {
        parent::init($request);
        $this->baseInit($request);
    }

    /**
     * @param  Request  $request
     * @return ResponseInterface
     * @throws GameModeNotFoundException
     * @throws TemplateDoesNotExistException
     * @throws ValidationException
     * @throws Throwable
     */
    public function show(Request $request): ResponseInterface {
        try {
            $this->initNewGameParams($request);
        } catch (NoActiveSystemsException) {
            // Nothing is set up yet (empty database): show the empty state instead of the form.
            return $this->view('pages/public/noGames');
        }
        $this->params->gameModes = $this->params->system !== null ?
          GameModeFactory::getAll(['system' => $this->params->system, 'public' => true])
          : [];
        $this->params->musicModes = MusicMode::query()->where('public = 1')->orderBy('order')->get();
        $this->initMusicGroups();
        $this->params->addCss = ['pages/newGamePublic.css'];

        /** @var string|null $game */
        $game = $request->getGet('game');

        $this->params->loadGame = ! empty($game) ? GameFactory::getByCode($game) : null;

        foreach ($this->decorators as $decorator) {
            if ($decorator->decorates('public') && method_exists($decorator, 'decoratePublic')) {
                $decorator->decoratePublic();
            }
        }

        return $this->view('pages/public/new-game')
            // An HTTP date is GMT: a local time zone's name is read as GMT, and the page stays cached hours longer.
            ->withAddedHeader('Expires', gmdate('D, d M Y H:i:s', time() + 60) . ' GMT');
    }
}
