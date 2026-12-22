<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Commands\AgentUnavailableException;
use App\Exceptions\ConnectionException;
use App\Exceptions\ConnectionTimeoutException;
use App\Models\System;
use App\Tools\Console\ConsoleGateway;
use App\Tools\Console\ConsoleGatewayFactory;
use Exception;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Dto\SuccessResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Psr\Http\Message\ResponseInterface;
use Spiral\RoadRunner\Metrics\Metrics;

class GameControl extends Controller
{
    public function __construct(
        private readonly Metrics               $metrics,
        private readonly ConsoleGatewayFactory $gateways,
    ) {
    }

    public function status(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $this->metrics->add('control_status', 1);
        $start = microtime(true);
        try {
            $response = $gateway->status();
        } catch (Exception $e) {
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['status']);
            return $this->respond(
                [
                    'status'    => 'error',
                    'error'     => 'Error while getting the game status',
                    'exception' => $e->getMessage(),
                ],
                500,
            );
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['status']);
        return $this->respond(new SuccessResponse(values: ['status' => $response]));
    }

    /**
     * How to reach the console of the system (the default one without a system), or null when there is no way.
     */
    private function getGateway(?System $system = null): ?ConsoleGateway {
        $system ??= System::getDefault();
        if ($system === null) {
            return null;
        }
        return $this->gateways->forSystem($system);
    }

    public function loadSafe(Request $request, ?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $this->metrics->add('control_load', 1);
        $start = microtime(true);
        /** @var string $modeName */
        $modeName = $request->getPost('mode', '');
        if (empty($modeName)) {
            return $this->respond(new ErrorResponse('Missing required parameter - mode'), 400);
        }
        try {
            $response = $gateway->status();
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        if ($response === 'PLAYING' || $response === 'DOWNLOAD') {
            return $this->respond(new SuccessResponse(values: ['status' => $response]));
        }
        try {
            $response = $gateway->load($modeName);
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['loadSafe']);
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }

    /**
     * @param  Exception|ConnectionTimeoutException  $e
     * @return ResponseInterface
     */
    private function lmxControlConnectionError(Exception|ConnectionTimeoutException $e): ResponseInterface {
        return $this->respond(
            new ErrorResponse(
                $e instanceof AgentUnavailableException
                    ? lang(
                        'Agent na počítači LaserMaxx není připojen. Zkontrolujte, že běží a že je v nastavení systému vidět jako připojený.',
                        context: 'errors',
                    )
                    : lang(
                        'Nepodařilo se připojit k aplikaci LaserMaxxControl. Zkontrolujte, že je spuštěná a dostupná.',
                        context: 'errors',
                    ),
                type: ErrorType::INTERNAL,
                detail: $e->getMessage(),
                exception: $e,
            ),
            503,
        );
    }

    public function load(Request $request, ?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_load', 1);
        /** @var string $modeName */
        $modeName = $request->getPost('mode', '');
        if (empty($modeName)) {
            return $this->respond(new ErrorResponse('Missing required parameter - mode'), 400);
        }
        try {
            $response = $gateway->load($modeName);
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['load']);
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }

    public function startSafe(Request $request, ?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_start', 1);
        try {
            $response = $gateway->status();
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        if ($response === 'PLAYING' || $response === 'DOWNLOAD') {
            return $this->respond(new SuccessResponse(values: ['status' => $response]));
        }
        if ($response === 'STANDBY') {
            /** @var string $modeName */
            $modeName = $request->getPost('mode', '');
            if (empty($modeName)) {
                return $this->respond(
                    [
                        'status' => 'error',
                        'error'  => 'Missing required parameter - mode',
                        'post'   => $request->getParsedBody(),
                    ],
                    400,
                );
            }
            try {
                $response = $gateway->loadStart($modeName);
            } catch (ConnectionException $e) {
                return $this->lmxControlConnectionError($e);
            }
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['loadStart']);
        } else {
            try {
                $response = $gateway->start();
            } catch (ConnectionException $e) {
                return $this->lmxControlConnectionError($e);
            }
            $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['start']);
        }
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }

    public function start(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_start', 1);
        try {
            $response = $gateway->start();
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['start']);
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }

    public function stop(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        $this->metrics->add('control_stop', 1);
        try {
            $response = $gateway->end();
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['end']);
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }

    public function retryDownload(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        try {
            $response = $gateway->retryDownload();
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['retryDownload']);
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }

    public function cancelDownload(?System $system = null): ResponseInterface {
        $gateway = $this->getGateway($system);
        if ($gateway === null) {
            return $this->respond(new ErrorResponse('LaserMaxx IP is not defined'), 500);
        }
        $start = microtime(true);
        try {
            $response = $gateway->cancelDownload();
        } catch (ConnectionException $e) {
            return $this->lmxControlConnectionError($e);
        }
        $this->metrics->set('control_time', (microtime(true) - $start) * 1000, ['cancelDownload']);
        if ($response !== 'ok') {
            return $this->respond(new ErrorResponse('API call failed', detail: $response), 500);
        }
        return $this->respond(new SuccessResponse());
    }
}
