<?php

declare(strict_types=1);

/**
 * @file      E405.php
 * @brief     Pages\E405 class
 * @author    Tomáš Vojík <vojik@wboy.cz>
 * @date      2021-09-22
 * @version   1.0
 * @since     1.0
 *
 * @ingroup   Pages
 */

namespace App\Http\Controllers;

use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\Core\Requests\Request;
use Lsr\Roadrunner\ErrorHandlers\HttpErrorHandler;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * @class   E405
 * @brief   405 error page
 *
 * @package Pages
 * @ingroup Pages
 *
 * @author  Tomáš Vojík <vojik@wboy.cz>
 * @version 1.0
 * @since   1.0
 */
class E405 extends Controller implements HttpErrorHandler
{
    /**
     * @var string $title Page name
     */
    protected string $title = '405';
    /**
     * @var string $description Page description
     */
    protected string $description = 'Method not allowed';

    public function showError(Request $request, ?Throwable $error = null): ResponseInterface {
        $this->init($request);
        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->respond(
                new ErrorResponse(
                    'Method not allowed',
                    type: ErrorType::ACCESS,
                    detail: $error?->getMessage(),
                    exception: $error,
                ),
                405,
            );
        }
        if (str_contains($request->getHeaderLine('Accept'), 'text/html')) {
            $this->params['exception'] = $error;
            return $this->view('errors/E405')
                ->withStatus(405);
        }

        return $this->respond(
            'Method not allowed - ' . ($error?->getMessage() ?? 'unknown error'),
            405,
            ['Content-Type' => 'text/plain'],
        );
    }
}
