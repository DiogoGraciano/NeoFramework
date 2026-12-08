<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

final class JsonController
{
    public function index(): JsonResponse
    {
        return new JsonResponse(['message' => 'Hello, World!']);
    }
}
