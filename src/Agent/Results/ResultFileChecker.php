<?php

declare(strict_types=1);

namespace App\Agent\Results;

/**
 * Asks the result parser of a system whether the content is a result file it can read.
 */
interface ResultFileChecker
{
    public function accepts(string $systemType, string $fileName, string $content): bool;
}
