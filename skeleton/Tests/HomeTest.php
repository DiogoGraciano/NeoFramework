<?php
declare(strict_types=1);

namespace Tests;

use App\Controllers\Main\HomeController;
use NeoFramework\Core\Testing\HttpTestCase;

final class HomeTest extends HttpTestCase
{
    protected function controllers(): array
    {
        return [HomeController::class];
    }

    public function testHomeReturnsOk(): void
    {
        $this->get('/')->assertOk();
    }

    public function testHealthReturnsJsonOk(): void
    {
        $this->getJson('/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok');
    }
}
