<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use Lsr\Caching\Cache;
use Lsr\Db\DB;
use Lsr\Orm\ModelRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Support\InProcessClient;

/**
 * Saving a group's payments from two computers (`POST /gameGroups/{id}`), and switching a group off by cleaning its table.
 *
 * Needs the database installed (`bin/console install`) and Redis; run with `composer test:integration`. Everything is
 * added inside a transaction that is rolled back.
 */
final class GameGroupSaveTest extends TestCase
{
    private const array ANN = ['playerName' => 'Ann', 'gamesPlayed' => 3, 'gamesPaid' => 3, 'priceGroupId' => null];
    private const array BOB = ['playerName' => 'Bob', 'gamesPlayed' => 2, 'gamesPaid' => 1, 'priceGroupId' => null];

    private int $group;

    protected function setUp(): void {
        self::forget();
        DB::getConnection()->begin();
        DB::insert('game_groups', ['name' => 'Payers', 'active' => 1]);
        $this->group = DB::getInsertId();
    }

    protected function tearDown(): void {
        DB::getConnection()->rollback();
        self::forget();
    }

    #[Test]
    public function payments_somebody_saved_meanwhile_are_not_written_over(): void {
        // As the first computer read it: nobody has paid. The empty object is what an empty `meta` is read as.
        self::assertSame(200, $this->save(['Ann' => self::ANN], new stdClass())->status);

        // The second one read the same before that save.
        $refused = $this->save(['Bob' => self::BOB], new stdClass());

        self::assertSame(409, $refused->status);
        self::assertSame(['Ann' => self::ANN], $refused->body['meta']['payment']);
        self::assertSame(['Ann' => self::ANN], $this->stored());

        // Over what the refusal told it; the order of players and fields does not matter.
        $seen = ['Ann' => array_reverse(self::ANN, true)];
        self::assertSame(200, $this->save(['Ann' => self::ANN, 'Bob' => self::BOB], $seen)->status);
        self::assertSame(['Ann' => self::ANN, 'Bob' => self::BOB], $this->stored());
    }

    #[Test]
    public function a_rename_and_cleaning_the_table_keep_the_payments(): void {
        self::assertSame(200, $this->save(['Ann' => self::ANN], new stdClass())->status);
        DB::insert('tables', ['name' => '1', 'id_group' => $this->group]);
        $table = DB::getInsertId();

        self::assertSame(200, $this->post('/gameGroups/' . $this->group, ['name' => 'Renamed'])->status);
        // No body, as the new page sends it (`null` was refused).
        self::assertSame(200, InProcessClient::send('POST', '/tables/' . $table . '/clean')->getStatusCode());

        self::forget();
        $row = DB::select('game_groups', '[name], [active]')->where('[id_group] = %i', $this->group)->fetch(cache: false);
        self::assertSame(['Renamed', 0], [$row?->name, $row?->active]);
        self::assertSame(['Ann' => self::ANN], $this->stored());
        self::assertNull(DB::select('tables', '[id_group]')->where('[id_table] = %i', $table)->fetchSingle(false));
    }

    /**
     * @param array<string, mixed> $payment
     *
     * @return object{status: int, body: array<string, mixed>}
     */
    private function save(array $payment, mixed $expected): object {
        return $this->post('/gameGroups/' . $this->group, ['meta' => ['payment' => $payment], 'expectedPayment' => $expected]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return object{status: int, body: array<string, mixed>}
     */
    private function post(string $path, array $body): object {
        $response = InProcessClient::send('POST', $path, json_encode($body, JSON_THROW_ON_ERROR));
        return (object) [
            'status' => $response->getStatusCode(),
            'body'   => json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array {
        self::forget();
        $response = InProcessClient::send('GET', '/gameGroups/' . $this->group);
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['meta']['payment'] ?? [];
    }

    private static function forget(): void {
        $cache = App::getService('cache');
        assert($cache instanceof Cache);
        $cache->clean([Cache::All => true]);
        ModelRepository::clearInstances();
    }
}
