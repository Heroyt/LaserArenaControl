<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Game\Infrastructure\UnifiedColumnLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class UnifiedColumnLimitsTest extends TestCase
{
    #[Test]
    public function a_decimal_holds_all_its_digits(): void {
        $limits = UnifiedColumnLimits::fromNeon(ROOT . 'vendor/lsr/lg-domain/migrations.neon');
        $columns = new ReflectionProperty($limits, 'limits')->getValue($limits);

        // decimal(11,4)
        self::assertEqualsWithDelta([-9999999.9999, 9999999.9999], $columns['game_player_stats_evo5']['relative_hits'], 1e-6);
    }
}
