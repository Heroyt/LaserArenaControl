<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Controllers\Health;
use App\Services\HealthCheck;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeProbe;

final class HealthControllerTest extends TestCase
{
    #[Test]
    public function healthy_dependencies_answer_200_with_a_json_body(): void {
        $response = new Health(new HealthCheck([new FakeProbe('database'), new FakeProbe('redis')]))->check();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']],
            json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function a_database_that_is_down_answers_503_naming_it(): void {
        $response = new Health(new HealthCheck([new FakeProbe('database', false), new FakeProbe('redis')]))->check();

        self::assertSame(503, $response->getStatusCode());
        $body = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('unavailable', $body['status']);
        self::assertSame(['database' => 'fail', 'redis' => 'ok'], $body['checks']);
    }

    #[Test]
    public function a_redis_that_is_down_answers_503_naming_it(): void {
        $response = new Health(new HealthCheck([new FakeProbe('database'), new FakeProbe('redis', false)]))->check();

        self::assertSame(503, $response->getStatusCode());
        $body = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['database' => 'ok', 'redis' => 'fail'], $body['checks']);
    }

    #[Test]
    public function the_response_never_discloses_why_a_check_failed(): void {
        $response = new Health(new HealthCheck([new FakeProbe('database', false)]))->check();

        self::assertStringNotContainsString('secret-host', (string)$response->getBody());
        self::assertStringNotContainsString('RuntimeException', (string)$response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }
}
