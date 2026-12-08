<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use Generator;
use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\Http\ServerSentEvent;
use NeoFramework\Core\Http\StreamedResponseFactory;
use Psr\Http\Message\ResponseInterface;
use stdClass;

/**
 * Broadcaster que publica envelopes JSON em `PubSubTransportInterface` e expõe
 * respostas Server-Sent Events (SSE) via `StreamedResponseFactory::eventStream()`.
 */
final readonly class RedisSseBroadcaster implements BroadcasterInterface
{
    public function __construct(
        private PubSubTransportInterface $transport,
        private int $pollLimit = 100,
    ) {
        if ($pollLimit < 1) {
            throw new InvalidArgumentException('Poll limit must be at least 1.');
        }
    }

    public function publish(BroadcastMessage $message): void
    {
        $this->transport->publish($message->channel, $message->toJsonEnvelope());
    }

    /**
     * Constrói uma resposta HTTP `text/event-stream` consumindo mensagens dos canais informados.
     *
     * Quando `$until` é `null`, o stream drena todas as mensagens disponíveis até `poll()` retornar vazio.
     *
     * @param list<string>                  $channels
     * @param (callable(int, int): bool)|null $until Recebe `($emittedCount, $pollCount)` e interrompe quando retornar `true`
     */
    public function streamResponse(
        array $channels,
        ?int $retryMs = 3000,
        ?callable $until = null,
    ): ResponseInterface {
        if ($channels === []) {
            throw new InvalidArgumentException('At least one channel must be provided for SSE streaming.');
        }

        if ($retryMs !== null && $retryMs < 0) {
            throw new InvalidArgumentException('SSE retry interval cannot be negative.');
        }

        return StreamedResponseFactory::eventStream(function () use ($channels, $retryMs, $until): Generator {
            $emitted = 0;
            $polls = 0;

            while (true) {
                $messages = $this->transport->poll($channels, $this->pollLimit);
                $polls++;

                if ($messages === []) {
                    if ($until === null || $until($emitted, $polls) === true) {
                        break;
                    }

                    continue;
                }

                foreach ($messages as $raw) {
                    yield $this->toServerSentEvent($raw['payload'], $retryMs);
                    $emitted++;

                    if ($until !== null && $until($emitted, $polls) === true) {
                        return;
                    }
                }
            }
        });
    }

    public function transport(): PubSubTransportInterface
    {
        return $this->transport;
    }

    private function toServerSentEvent(string $payload, ?int $retryMs): ServerSentEvent
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new ServerSentEvent(data: $payload, retry: $retryMs);
        }

        if (!is_array($decoded) || !array_key_exists('event', $decoded) || !array_key_exists('data', $decoded)) {
            return new ServerSentEvent(data: $payload, retry: $retryMs);
        }

        $event = is_string($decoded['event']) && $decoded['event'] !== '' ? $decoded['event'] : null;
        $id = is_string($decoded['id'] ?? null) && $decoded['id'] !== '' ? $decoded['id'] : null;
        $rawData = $decoded['data'];

        if (is_string($rawData)) {
            $data = $rawData;
        } elseif (is_array($rawData)) {
            $data = BroadcastMessage::encodeJson($rawData === [] ? new stdClass() : $rawData);
        } else {
            $data = BroadcastMessage::encodeJson($rawData);
        }

        return new ServerSentEvent(
            data: $data,
            event: $event,
            id: $id,
            retry: $retryMs,
        );
    }
}
