<?php

declare(strict_types=1);

namespace App\Agent\Live;

/**
 * One thing to tell the screens: a live event of a game of a system, the envelope a Mercure update will carry
 * (LAC-23). The topic is per system, so a screen follows one arena's console. `replayed` is true for an event the agent
 * held back through an outage: it was observed long before it arrived, so a screen may not want to animate it.
 */
final readonly class LiveUpdate
{
    public function __construct(
        public int       $systemId,
        public string    $run,
        public ?int      $gameSeq,
        public LiveEvent $event,
        public bool      $replayed = false,
    ) {
    }

    public function topic(): string {
        return 'lac/live/' . $this->systemId;
    }

    /**
     * @return array<string, mixed>
     */
    public function envelope(): array {
        return [
            'type'    => 'live',
            'system'  => $this->systemId,
            'run'     => $this->run,
            'gameSeq' => $this->gameSeq,
            'replayed' => $this->replayed,
            'event'   => $this->event->toArray(),
        ];
    }
}
