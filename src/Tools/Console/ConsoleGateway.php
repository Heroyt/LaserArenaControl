<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Exceptions\ConnectionException;

/**
 * How `GameControl` drives the LaserMaxx console of one system: the commands of `LMXController`, whichever way they
 * reach the console (the TCP control app today, the PC agent behind the `agentcontrol` feature).
 *
 * An answer is `ok` when the console did what was asked, otherwise the text it gave, as `LMXController` returned it.
 */
interface ConsoleGateway
{
    /**
     * @return string `STANDBY`, `ARMED`, `PLAYING`, `DOWNLOAD`, `DOWNLOADING` (the agent only: a download that needs no
     *     decision) or `UNKNOWN` when the agent cannot tell
     * @throws ConnectionException
     */
    public function status(): string;

    /**
     * @throws ConnectionException
     */
    public function load(string $mode): string;

    /**
     * @throws ConnectionException
     */
    public function loadStart(string $mode): string;

    /**
     * @throws ConnectionException
     */
    public function start(): string;

    /**
     * @throws ConnectionException
     */
    public function end(): string;

    /**
     * @throws ConnectionException
     */
    public function retryDownload(): string;

    /**
     * @throws ConnectionException
     */
    public function cancelDownload(): string;
}
