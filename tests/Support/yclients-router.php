<?php

// Роутер встроенного сервера для YclientsTest: ответы в формате API yclients.

$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$auth   = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

header('Content-Type: application/json');

if (strpos($path, '/denied/') === 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'meta' => ['message' => 'Нет доступа']], JSON_UNESCAPED_UNICODE);
    return true;
}

$data = [['id' => 1, 'auth' => $auth]];

if ($method === 'POST' && substr($path, -15) === '/booking_forms/') {
    http_response_code(201);
    $data = ['id' => 42];
}

echo json_encode(['success' => true, 'data' => $data]);

return true;
