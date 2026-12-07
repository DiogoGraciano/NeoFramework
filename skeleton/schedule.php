<?php
declare(strict_types=1);

use NeoFramework\Core\Scheduler;

/*
 * Registre aqui as tarefas agendadas da aplicação.
 * Execute manualmente com `php neof schedule:run` ou em loop com `php neof schedule:work`.
 *
 * Exemplo:
 * Scheduler::call(static function (): void {
 *     // ...
 * })->everyMinute();
 */
