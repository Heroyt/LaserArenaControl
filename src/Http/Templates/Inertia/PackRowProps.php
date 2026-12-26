<?php

declare(strict_types=1);

namespace App\Http\Templates\Inertia;

/**
 * One pack of "Stav vest" (assets/js/design-system/ui/AppPackTable/types.ts mirrors it). Texts and dates are
 * composed here, in the request's language.
 */
final readonly class PackRowProps
{
    /**
     * @param list<array{text: string, hint: string}> $reasons
     * @param list<int> $history
     * @param array{date: string, parts: string, note: string}|null $repair
     * @param list<string> $service
     */
    public function __construct(
        public int     $id,
        public int     $num,
        public string  $type,
        public string  $severity,
        public string  $severityLabel,
        public array   $reasons,
        public string  $info,
        public string  $status,
        public ?int    $level,
        public bool    $empty,
        public array   $history,
        public int     $lost,
        public int     $dropouts,
        public ?string $lastContact,
        public ?array  $repair,
        public array   $service,
        public bool    $chargeable,
    ) {
    }
}
