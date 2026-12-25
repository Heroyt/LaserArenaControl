<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

/** One language of the language switch. */
final readonly class LanguageProps
{
    public function __construct(
        public string $id,
        public string $country,
        public string $flag,
        public bool   $current,
    ) {
    }
}
