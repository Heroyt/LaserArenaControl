<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Gate\Models\GateType;
use Lsr\Interfaces\RequestFactoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Golden\GoldenFixtures;

/**
 * Same-host links of core 0.7 are relative; a gate URL is shown and copied to other devices, so it stays absolute.
 */
final class GateTypeUrlTest extends TestCase
{
    #[Test]
    public function the_gate_url_is_absolute(): void {
        GoldenFixtures::useApplicationContainer();
        $factory = App::getContainer()->getByType(RequestFactoryInterface::class);
        App::getInstance()->setRequest(
            $factory->fromPsrRequest(new Psr17Factory()->createServerRequest('GET', 'https://arena.example/settings/gate')),
        );
        $gate = new GateType();
        $gate->slug = 'default';

        self::assertSame('https://arena.example/gate/default', $gate->getUrl());
    }
}
