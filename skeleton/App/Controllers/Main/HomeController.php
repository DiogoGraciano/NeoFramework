<?php
declare(strict_types=1);

namespace App\Controllers\Main;

use App\View\Layout\Main;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;
use NeoFramework\Core\Support\ProjectRoot;

final class HomeController extends Controller
{
    #[Route('/', ['GET'], false, 'home')]
    public function index(): Response
    {
        $root = rtrim(ProjectRoot::path(), '/\\');
        $hasAssets = is_file($root . '/hot') || is_file($root . '/public/build/manifest.json');

        if ($hasAssets) {
            return $this->html(new Main('NeoFramework', '<h1>NeoFramework</h1>'));
        }

        return $this->html('<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>NeoFramework</title></head><body><h1>NeoFramework</h1></body></html>');
    }

    #[Route('/health', ['GET'], false, 'health')]
    public function health(): Response
    {
        return $this->json(['status' => 'ok']);
    }
}
