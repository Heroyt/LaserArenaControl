<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\GameModels\Vest;
use App\Models\System;
use App\Services\LaserLiga\LigaApi;
use DateTimeImmutable;
use Lsr\Db\DB;
use Lsr\LaserLiga\Enums\VestStatus;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\TestCase;
use Spiral\RoadRunner\Metrics\Metrics;
use Symfony\Component\Serializer\Serializer;
use Tests\Mocks\ClientMock;
use Tests\Mocks\GuzzleFactoryMock;

/**
 * Needs an installed database (`composer test:db`). The installation seeds no vests: the test creates the three the
 * mocked LaserLiga knows, inside a transaction that is rolled back.
 */
class LigaApiTest extends TestCase
{
    public function test_sync_vest(): void {
        $metrics = $this->createStub(Metrics::class);
        /** @var Serializer $serializer */
        $serializer = App::getService('symfony.serializer');
        $client = new ClientMock();
        $guzzleFactory = new GuzzleFactoryMock($client);
        $connection = DB::getConnection();
        $api = new LigaApi('', '', $metrics, $serializer, $guzzleFactory);

        $connection->begin();
        try {
            DB::delete(Vest::TABLE, ['1=1']);
            $system = System::get(1);
            foreach ([1 => VestStatus::BROKEN, 2 => VestStatus::OK, 3 => VestStatus::OK] as $number => $status) {
                $vest = new Vest();
                $vest->vestNum = (string) $number;
                $vest->system = $system;
                $vest->status = $status;
                $vest->info = 'abcd';
                // Older than what LaserLiga sends, so LaserLiga's state wins
                $vest->updatedAt = new DateTimeImmutable('2024-01-01');
                self::assertTrue($vest->save());
            }

            $api->syncVests();

            // Read again what was saved
            ModelRepository::clearInstances();
            $vests = [];
            foreach (Vest::getForSystem('evo5') as $vest) {
                $vests[$vest->vestNum] = $vest;
            }
        } finally {
            $connection->rollback();
            ModelRepository::clearInstances();
        }

        $this->assertCount(2, $client->history);
        $this->assertEquals('GET', $client->history[0]['method']);
        $this->assertEquals('/api/vests', $client->history[0]['uri']);

        $this->assertEquals('POST', $client->history[1]['method']);
        $this->assertEquals('/api/vests', $client->history[1]['uri']);

        // Check if vests were updated
        $this->assertEquals(VestStatus::OK, $vests['1']->status);
        $this->assertEquals(null, $vests['1']->info);
        $this->assertEquals(VestStatus::PLAYABLE, $vests['2']->status);
        $this->assertEquals('test', $vests['2']->info);
        $this->assertEquals(VestStatus::BROKEN, $vests['3']->status);
        $this->assertEquals('error', $vests['3']->info);
    }
}
