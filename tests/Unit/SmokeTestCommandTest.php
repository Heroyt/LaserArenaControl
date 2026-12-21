<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Cli\Commands\SmokeTestCommand;
use App\Services\HealthCheck;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\FakeProbe;

final class SmokeTestCommandTest extends TestCase
{
    #[Test]
    public function exits_0_and_prints_every_check_when_all_pass(): void {
        $tester = $this->runCommand([new FakeProbe('database'), new FakeProbe('redis')], new FakeProbe('page-render'));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('database', $display);
        self::assertStringContainsString('redis', $display);
        self::assertStringContainsString('page-render', $display);
        self::assertStringNotContainsString('FAIL', $display);
    }

    #[Test]
    public function exits_1_when_a_dependency_is_down_and_still_prints_all_checks(): void {
        $tester = $this->runCommand([new FakeProbe('database', false), new FakeProbe('redis')], new FakeProbe('page-render'));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('FAIL', $display);
        self::assertStringContainsString('database is down', $display);
        self::assertStringContainsString('page-render', $display);
    }

    #[Test]
    public function exits_1_when_only_the_page_render_fails(): void {
        $tester = $this->runCommand([new FakeProbe('database'), new FakeProbe('redis')], new FakeProbe('page-render', false));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /**
     * @param list<FakeProbe> $probes
     */
    private function runCommand(array $probes, FakeProbe $smoke): CommandTester {
        $tester = new CommandTester(new SmokeTestCommand(new HealthCheck($probes), $smoke));
        $tester->execute([]);
        return $tester;
    }
}
