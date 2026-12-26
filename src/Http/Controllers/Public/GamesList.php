<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Core\Info;
use App\Game\Application\Query\GameFilter;
use App\Game\Application\UnifiedGamesSwitch;
use App\Game\Application\View\GameViews;
use App\GameModels\Factory\GameFactory;
use App\Http\Templates\Public\GamesDetailTemplate;
use App\Http\Templates\Public\GamesListTemplate;
use DateTimeImmutable;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\Exception\ValidationException;
use Endroid\QrCode\Writer\SvgWriter;
use JsonException;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Request;
use Lsr\Exceptions\TemplateDoesNotExistException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class GamesList extends Controller
{
    public function __construct(
        private readonly UnifiedGamesSwitch $unified,
        private readonly GameViews          $views,
    ) {
    }

    public function show(Request $request): ResponseInterface {
        $this->params = new GamesListTemplate($this->params);

        /** @var string $date */
        $date = $request->getGet('date', 'now');
        $day = new DateTimeImmutable($date);
        $this->params->date = $day;
        $this->params->games = $this->unified->enabled
            ? $this->views->find(new GameFilter(from: $day, to: $day, finished: true))
            : GameFactory::getByDate($day, true);

        return $this->view('pages/public/list');
    }

    /**
     * @param  non-empty-string  $code
     * @return ResponseInterface
     * @throws ValidationException
     * @throws JsonException
     * @throws TemplateDoesNotExistException
     * @throws Throwable
     */
    public function detail(string $code): ResponseInterface {
        $this->params = new GamesDetailTemplate($this->params);

        $this->params->publicUrl = trailingSlashIt(Info::get('liga_api_url', 'https://laserliga.cz')) . 'g/' . $code;
        $this->params->code = $code;
        $game = $this->unified->enabled ? $this->views->byCode($code) : GameFactory::getByCode($code);
        if ($game === null) {
            return $this->view('pages/public/notFound')->withStatus(404);
        }
        $this->params->game = $game;
        $qr = new Builder(
            writer: new SvgWriter(),
            data: $this->params->publicUrl,
            encoding: new Encoding('UTF-8'),
        )
            ->build()
            ->getString();
        assert( ! empty($qr));
        $this->params->qr = $qr;

        return $this->view('pages/public/detail');
    }
}
