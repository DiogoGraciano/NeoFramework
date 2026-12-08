<?php

declare(strict_types=1);

$handler = static function (): void {
    header('Content-Type: application/json');
    echo json_encode(['message' => 'Hello, World!'], JSON_THROW_ON_ERROR);
};

while (frankenphp_handle_request($handler)) {
    // persistent worker loop
}
