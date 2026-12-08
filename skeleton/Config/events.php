<?php

declare(strict_types=1);

/**
 * Listeners da aplicação, por classe de evento.
 *
 * Use class-string: o mapa é validado por `neof event:list` e um listener
 * inexistente falha ali, não no meio de uma requisição. O segundo elemento,
 * quando presente, é a prioridade — maior roda antes.
 *
 *   use NeoFramework\Core\Events\ResponseCreated;
 *
 *   return [
 *       ResponseCreated::class => [
 *           App\Listeners\RecordLatency::class,
 *           [App\Listeners\WarnOnSlowRequest::class, 10],
 *       ],
 *   ];
 *
 * Para métricas HTTP prontas — latência, status e rota — registre o listener do
 * Core nos dois eventos e ligue um exporter em Config/container.php. Sem exporter
 * o binding padrão descarta tudo. Ver documentação: Observabilidade.
 *
 *   use NeoFramework\Core\Events\ExceptionRaised;
 *   use NeoFramework\Core\Observability\HttpMetricsListener;
 *
 *   return [
 *       ResponseCreated::class  => [HttpMetricsListener::class],
 *       ExceptionRaised::class  => [HttpMetricsListener::class],
 *   ];
 *
 * Filas, migrações e autenticação também emitem eventos — JobProcessing,
 * JobProcessed, JobFailed, MigrationApplied, MigrationReverted,
 * UserAuthenticated e UserLoggedOut. Ver documentação: Eventos.
 */
return [];
