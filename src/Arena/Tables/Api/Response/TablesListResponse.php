<?php

declare(strict_types=1);

namespace App\Arena\Tables\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema    : 'TablesList',
    properties: [
        'tables' => new OA\Property(
            'tables',
            type: 'array',
            items: new OA\Items(
                ref: '#/components/schemas/Table',
            ),
        ),

    ],
    type      : 'object',
)]
class TablesListResponse
{
}
