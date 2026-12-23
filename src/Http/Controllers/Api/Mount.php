<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\Telemetry\Telemetry;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Request;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Psr\Http\Message\ResponseInterface;

class Mount extends ApiController
{
    public function mount(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'mount');
            $logger->info('Remounting all (' . $request->getIp() . ')');
        } catch (DirectoryCreationException $e) {
            $logger = null;
        }

        /** @var string|false $out */
        $out = exec('mount -a 2>&1', $output, $returnCode);

        if ($out === false || $returnCode !== 0) {
            $logger?->warning('Cannot execute command');
            $logger?->debug(json_encode($out, JSON_THROW_ON_ERROR));
            $logger?->debug(json_encode($output, JSON_THROW_ON_ERROR));
            return $this->respond(['error' => 'Cannot execute mount', 'errorCode' => $returnCode], 500);
        }
        return $this->respond(['success' => true]);
    }
}
