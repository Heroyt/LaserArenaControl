<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Tools\LMXController;

/**
 * The control path LAC has always used: TCP to the control app on the LaserMaxx PC (`LMXController`).
 */
readonly class LmxTcpConsoleGateway implements ConsoleGateway
{
    /**
     * @param non-empty-string $ip
     */
    public function __construct(private string $ip) {
    }

    public function status(): string {
        return LMXController::getStatus($this->ip);
    }

    public function load(string $mode): string {
        return LMXController::load($this->ip, $mode);
    }

    public function loadStart(string $mode): string {
        return LMXController::loadStart($this->ip, $mode);
    }

    public function start(): string {
        return LMXController::start($this->ip);
    }

    public function end(): string {
        return LMXController::end($this->ip);
    }

    public function retryDownload(): string {
        return LMXController::retryDownload($this->ip);
    }

    public function cancelDownload(): string {
        return LMXController::cancelDownload($this->ip);
    }
}
