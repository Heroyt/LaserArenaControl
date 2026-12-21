<?php

declare(strict_types=1);

namespace App\Arena\Tables\Controllers;

use App\Arena\Tables\Models\Table;
use Lsr\Core\Controllers\Controller;
use Lsr\Core\Requests\Dto\ErrorResponse;
use Lsr\Core\Requests\Enums\ErrorType;
use Lsr\ObjectValidation\Exceptions\ValidationException;
use OpenApi\Attributes as OA;
use Psr\Http\Message\ResponseInterface;

class TablesController extends Controller
{
    /**
     * @param Table $table
     *
     * @return ResponseInterface
     * @throws ValidationException
     */
    #[OA\Post('/tables/{id}/clean')]
    #[OA\Parameter(name: 'id', description: 'Table ID', in: 'path', required: true)]
    #[OA\Response(response: 200, description: 'Table cleaned', content: new OA\JsonContent(ref: '#/components/schemas/Table'))]
    #[OA\Response(response: 500, description: 'Error', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'))]
    public function cleanTable(Table $table): ResponseInterface {
        if ( ! $table->clean()) {
            return $this->respond(new ErrorResponse('Clean failed', ErrorType::INTERNAL), 500);
        }

        return $this->respond($table);
    }

    #[OA\Get('/tables/{id}')]
    #[OA\Parameter(name: 'id', description: 'Table ID', in: 'path', required: true)]
    #[OA\Response(response: 200, description: 'Table cleaned', content: new OA\JsonContent(ref: '#/components/schemas/Table'))]
    #[OA\Response(response: 404, description: 'Table not found', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'))]
    public function get(Table $table): ResponseInterface {
        return $this->respond($table);
    }


    #[OA\Get('/tables')]
    #[OA\Response(response: 200, description: 'All tables', content: new OA\JsonContent(ref: '#/components/schemas/TablesList'))]
    public function getAll(): ResponseInterface {
        return $this->respond(['tables' => array_values(Table::getAll())]);
    }
}
