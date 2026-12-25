<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\System;
use App\Packs\PackBoard;
use Lsr\Core\Controllers\ApiController;
use Psr\Http\Message\ResponseInterface;

/**
 * The signs of the packs of one system for the new game page.
 */
class Packs extends ApiController
{
    public function __construct(
        private readonly PackBoard $board,
    ) {
    }

    public function signs(System $system): ResponseInterface {
        return $this->respond($this->board->signs((int) $system->id), headers: ['Cache-Control' => 'no-store']);
    }
}
