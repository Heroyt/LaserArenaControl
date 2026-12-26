<?php

declare(strict_types=1);

namespace App\Gate\Screens;

use App\Core\Info;
use App\Game\Application\View\GameView;
use App\GameModels\Game\Game;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Exception\ValidationException;
use Endroid\QrCode\Writer\SvgWriter;

trait WithGameQR
{
    /**
     * Get SVG QR code for game
     *
     * @return non-empty-string
     * @throws ValidationException
     * @phpstan-ignore missingType.generics
     */
    protected function getQR(Game|GameView $game): string {
        $return = new Builder(
            writer: new SvgWriter(),
            data: $this->getPublicUrl($game),
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Low,
        )
            ->build()
            ->getString();
        assert( ! empty($return));
        return $return;
    }

    /**
     * @return non-empty-string
     * @phpstan-ignore missingType.generics
     */
    protected function getPublicUrl(Game|GameView $game): string {
        /** @var string $url */
        $url = Info::get('liga_api_url');
        return trailingSlashIt($url) . 'g/' . $game->code . '?mtm_campaign=QR&mtm_kwd=gate';
    }
}
