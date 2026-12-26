<?php

declare(strict_types=1);

// Router of `php -S` for tests: an API that refuses every request and repeats what it was sent.
$key = substr((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), strlen('Bearer '));

http_response_code(403);
header('Content-Type: application/json');
header('Set-Cookie: session=' . $key . '; Path=/');
echo json_encode(['received' => ['token' => $key]], JSON_THROW_ON_ERROR);
