<?php

declare(strict_types=1);

namespace App\Tools\Console;

use App\Agent\AgentStatusReader;
use App\Agent\Commands\AgentCommandService;
use App\Agent\Commands\AgentCommandType;
use App\Agent\Commands\AgentReply;
use App\Models\System;
use App\Tools\LMXController;

/**
 * The control path through the PC agent (LAC-34): the generic commands of `docs/protocol.md`.
 *
 * A load carries what the console needs for now: the profile name (`mode`) and the content of the game file LAC wrote for
 * it (`0000.game`, base64 in `game`), so the agent need not reach LAC's share. The profile writing and the new loading
 * flow (LAC-40) come later.
 */
readonly class AgentConsoleGateway implements ConsoleGateway
{
    /** A command is one line of at most 1 MiB; the base64 of a larger game file would not fit. */
    private const int MAX_GAME_FILE_BYTES = 524288;

    public function __construct(
        private System            $system,
        private AgentCommandService $commands,
        private AgentStatusReader $status,
        private GameLoadFileReader $loadFile,
    ) {
    }

    public function status(): string {
        // The agent reports its console state with every heartbeat: no round trip when that is fresh.
        $state = $this->status->freshConsoleState((int) $this->system->id);
        if ($state !== null) {
            return $state;
        }

        $reply = $this->send(AgentCommandType::STATUS);
        return $reply->ok ? ($reply->status ?? 'UNKNOWN') : $reply->failureText();
    }

    public function load(string $mode): string {
        return $this->answer($this->send(AgentCommandType::LOAD, $this->loadParams($mode)));
    }

    public function loadStart(string $mode): string {
        return $this->answer($this->send(AgentCommandType::LOAD_START, $this->loadParams($mode)));
    }

    public function start(): string {
        return $this->answer($this->send(AgentCommandType::START));
    }

    public function end(): string {
        return $this->answer($this->send(AgentCommandType::END));
    }

    public function retryDownload(): string {
        return $this->answer($this->send(AgentCommandType::RETRY_DOWNLOAD));
    }

    public function cancelDownload(): string {
        return $this->answer($this->send(AgentCommandType::CANCEL_DOWNLOAD));
    }

    /**
     * @param array<string, string> $params
     */
    private function send(AgentCommandType $type, array $params = []): AgentReply {
        return $this->commands->send((int) $this->system->id, $type, $params);
    }

    private function answer(AgentReply $reply): string {
        return $reply->ok ? LMXController::OK_MESSAGE : $reply->failureText();
    }

    /**
     * @return array<string, string>
     */
    private function loadParams(string $mode): array {
        $params = ['mode' => $mode];
        $content = $this->loadFile->read($this->system);
        if ($content !== null && strlen($content) <= self::MAX_GAME_FILE_BYTES) {
            $params['gameFile'] = '0000.game';
            $params['game'] = base64_encode($content);
        }
        return $params;
    }
}
