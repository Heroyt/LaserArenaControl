<?php

declare(strict_types=1);

namespace App\Agent\Results;

use App\Core\App;
use Lsr\Lg\Results\AbstractResultsParser;
use Nette\DI\MissingServiceException;

readonly class ParserResultFileChecker implements ResultFileChecker
{
    public function accepts(string $systemType, string $fileName, string $content): bool {
        try {
            $parser = App::getService('result.parser.' . $systemType);
        } catch (MissingServiceException) {
            return false;
        }
        return $parser instanceof AbstractResultsParser && $parser::checkFile($fileName, $content);
    }
}
