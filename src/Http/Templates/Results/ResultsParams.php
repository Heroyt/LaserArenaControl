<?php

declare(strict_types=1);

namespace App\Http\Templates\Results;

use App\Game\Application\View\GameView;
use App\Game\Application\View\TodayView;
use App\GameModels\Game\Game;
use App\GameModels\Game\PrintStyle;
use App\GameModels\Game\PrintTemplate;
use App\GameModels\Game\Today;
use Lsr\Core\Controllers\TemplateParameters;

class ResultsParams extends TemplateParameters
{
    /**
     * @param  Game<*, *>|GameView  $game A legacy model or a view of a unified game
     * @param  PrintStyle  $style
     * @param  PrintTemplate  $template
     * @param  Today|TodayView  $today
     * @param  non-empty-string  $publicUrl
     * @param  non-empty-string  $qr
     * @param  non-empty-string  $lang
     * @param  int<1,max>  $copies
     * @param  bool  $colorless
     */
    public function __construct(
        public Game|GameView   $game,
        public PrintStyle    $style,
        public PrintTemplate $template,
        public Today|TodayView $today,
        public string        $publicUrl,
        public string        $qr,
        public string        $lang,
        public int           $copies = 1,
        public bool          $colorless = false,
    ) {
    }
}
