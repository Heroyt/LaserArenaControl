<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Core\App;
use App\Core\Telemetry\Telemetry;
use Lsr\Core\Controllers\ApiController;
use Lsr\Core\Requests\Request;
use Lsr\Logging\Exceptions\DirectoryCreationException;
use Psr\Http\Message\ResponseInterface;

class Debug extends ApiController
{
    public function disable(): ResponseInterface {
        /** @var string $contents */
        $contents = file_get_contents(PRIVATE_DIR . 'config.ini');
        if (
            file_put_contents(
                PRIVATE_DIR . 'config.ini',
                str_replace('DEBUG = true', 'DEBUG = false', $contents),
            ) === false
        ) {
            return $this->respond(['error' => 'Cannot write to config file.'], 500);
        }
        return $this->respond(['success' => true]);
    }

    public function incrementCache(): ResponseInterface {
        $version = App::getInstance()->getCacheVersion();
        /** @var string $contents */
        $contents = file_get_contents(PRIVATE_DIR . 'config.ini');
        if (
            file_put_contents(
                PRIVATE_DIR . 'config.ini',
                str_replace('CACHE_VERSION = ' . $version, 'CACHE_VERSION = ' . ($version + 1), $contents),
            ) === false
        ) {
            return $this->respond(['error' => 'Cannot write to config file.'], 500);
        }
        return $this->respond(['success' => true]);
    }

    public function enable(): ResponseInterface {
        /** @var string $contents */
        $contents = file_get_contents(PRIVATE_DIR . 'config.ini');
        if (
            file_put_contents(
                PRIVATE_DIR . 'config.ini',
                str_replace('DEBUG = false', 'DEBUG = true', $contents),
            ) === false
        ) {
            return $this->respond(['error' => 'Cannot write to config file.'], 500);
        }
        return $this->respond(['success' => true]);
    }

    public function pwd(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'mount');
            $logger->info('Executing pwd (' . $request->getIp() . ')');
        } catch (DirectoryCreationException) {
            $logger = null;
        }

        /** @var string|false $out */
        $out = exec('pwd 2>&1', $output, $returnCode);

        if ($out === false || $returnCode !== 0) {
            $logger?->warning('Cannot execute command');
            $logger?->debug(json_encode($out, JSON_THROW_ON_ERROR));
            $logger?->debug(json_encode($output, JSON_THROW_ON_ERROR));
            return $this->respond(['error' => 'Cannot execute pwd', 'errorCode' => $returnCode], 500);
        }
        return $this->respond(['success' => true, 'output' => $out]);
    }

    public function glob(Request $request): ResponseInterface {
        /** @var string $param */
        $param = $request->getGet('param', '');
        $param = urldecode($param);
        if (empty($param)) {
            return $this->respond(['error' => 'Missing required argument "param".'], 400);
        }
        return $this->respond(['success' => true, 'output' => glob($param)]);
    }

    public function whoami(Request $request): ResponseInterface {
        try {
            $logger = Telemetry::logger(LOG_DIR . 'api/', 'mount');
            $logger->info('Executing whoami (' . $request->getIp() . ')');
        } catch (DirectoryCreationException) {
            $logger = null;
        }

        /** @var string|false $out */
        $out = exec('whoami 2>&1', $output, $returnCode);

        if ($out === false || $returnCode !== 0) {
            $logger?->warning('Cannot execute command');
            $logger?->debug(json_encode($out, JSON_THROW_ON_ERROR));
            $logger?->debug(json_encode($output, JSON_THROW_ON_ERROR));
            return $this->respond(['error' => 'Cannot execute whoami', 'errorCode' => $returnCode], 500);
        }
        return $this->respond(['success' => true, 'output' => $out]);
    }
}
