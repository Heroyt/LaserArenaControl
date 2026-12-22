<?php

declare(strict_types=1);

/**
 * @author Tomáš Vojík <xvojik00@stud.fit.vutbr.cz>, <vojik@wboy.cz>
 */

namespace App\Services;

use App\Core\App;
use App\Services\Mercure\MercureHub;

/**
 * Service for broadcasting events to front-end users, through the Mercure hub
 */
class EventService
{
    /** The arena-wide topic of the events; the client is `assets/js/EventServer.ts`. */
    public const string TOPIC = 'lac/events';

    public function __construct(
        private readonly MercureHub $hub,
    ) {
    }

    /**
     * The URL the browser subscribes to, for the templates.
     */
    public static function getEventUrl(): string {
        /** @var MercureHub $hub */
        $hub = App::getServiceByType(MercureHub::class);

        return $hub->subscribeUrl(self::TOPIC);
    }

    /**
     * Trigger a new event to be broadcast. It never fails the caller: without the hub the event is lost.
     *
     * @param  string|array<string,mixed>  $message  Event content
     *
     * @return bool Success
     */
    public function trigger(string $type, string|array $message): bool {
        return $this->hub->publish(self::TOPIC, ['type' => $type, 'data' => $message, 'time' => time()]);
    }
}
