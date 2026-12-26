<?php

declare(strict_types=1);

namespace Tests\Support\HandEdits;

use App\Services\Mercure\MercureHub;

/**
 * Keeps what would be sent to the browsers instead of sending it.
 */
final class RecordingMercureHub extends MercureHub
{
    /** @var list<array<string, mixed>> */
    public array $published = [];

    public function __construct() {
    }

    public function publish(string $topic, array $data): bool {
        $this->published[] = ['topic' => $topic] + $data;
        return true;
    }
}
