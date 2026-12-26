<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\PriceGroup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PriceGroupTest extends TestCase
{
    #[Test]
    public function a_price_is_stored_to_the_heller_it_was_entered_with(): void {
        $group = new PriceGroup();
        $wrong = [];
        for ($hellers = 1; $hellers <= 50_000; $hellers++) {
            // As the API and the settings form pass it on.
            $entered = (float) number_format($hellers / 100, 2, '.', '');
            $group->setPrice($entered);
            if ($group->price !== $hellers) {
                $wrong[number_format($entered, 2, '.', '')] = $group->price;
            }
        }

        self::assertSame([], array_slice($wrong, 0, 3, true), count($wrong) . ' prices are stored wrong');
    }
}
