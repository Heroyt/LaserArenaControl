<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\SystemType;
use App\Packs\PackIntake;
use App\Packs\PackRepository;
use App\Packs\PackSettings;
use App\Services\EventService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class PackIntakeEventTest extends TestCase
{
    #[Test]
    public function an_imported_game_tells_the_open_overviews(): void {
        $events = $this->createMock(EventService::class);
        $events->expects($this->once())->method('trigger')->with('packs-changed', '');
        $repository = $this->createMock(PackRepository::class);
        $repository->expects($this->once())->method('saveGame');
        $intake = new PackIntake($repository, $this->createStub(PackSettings::class), $this->createStub(ClockInterface::class), $events);

        $at = new DateTimeImmutable('2026-01-15 12:00:00');
        $intake->results(SystemType::EVO6, 'agent://1/0001.game', "PACK{  2,0,0}#\r\nPACKX{  2,0,0}#\r\n", '0001', $at, $at);
    }
}
