<?php

declare(strict_types=1);

namespace App\Controllers;

use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;

final class JsonController extends Controller
{
    #[Route('/json', ['GET'], false, 'bench.json')]
    public function index(): Response
    {
        return $this->json(['message' => 'Hello, World!']);
    }
}
