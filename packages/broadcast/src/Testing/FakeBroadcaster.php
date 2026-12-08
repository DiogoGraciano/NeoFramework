<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Testing;

use InvalidArgumentException;
use NeoFramework\Broadcast\BroadcasterInterface;
use NeoFramework\Broadcast\BroadcastMessage;
use PHPUnit\Framework\Assert;

/**
 * Broadcaster em memória para asserções determinísticas em testes sem I/O externo.
 */
final class FakeBroadcaster implements BroadcasterInterface
{
    /** @var list<BroadcastMessage> */
    private array $messages = [];

    public function publish(BroadcastMessage $message): void
    {
        $this->messages[] = $message;
    }

    /**
     * @param string|(callable(BroadcastMessage): bool)  $eventOrFilter
     * @param (callable(BroadcastMessage): bool)|null    $filter
     */
    public function assertBroadcasted(string|callable $eventOrFilter, ?callable $filter = null): void
    {
        if (is_callable($eventOrFilter) && !is_string($eventOrFilter)) {
            $matches = array_values(array_filter($this->messages, $eventOrFilter));
            Assert::assertGreaterThan(
                0,
                count($matches),
                'Nenhuma mensagem transmitida correspondeu ao filtro esperado.',
            );

            return;
        }

        $matches = $this->matchingMessages(event: $eventOrFilter, filter: $filter);
        Assert::assertGreaterThan(
            0,
            count($matches),
            sprintf('Nenhuma mensagem com o evento "%s" foi transmitida.', $eventOrFilter),
        );
    }

    /**
     * @param string|(callable(BroadcastMessage): bool)  $eventOrFilter
     * @param (callable(BroadcastMessage): bool)|null    $filter
     */
    public function assertNotBroadcasted(string|callable $eventOrFilter, ?callable $filter = null): void
    {
        if (is_callable($eventOrFilter) && !is_string($eventOrFilter)) {
            $matches = array_values(array_filter($this->messages, $eventOrFilter));
            Assert::assertCount(
                0,
                $matches,
                'Uma mensagem correspondente ao filtro foi transmitida e não deveria.',
            );

            return;
        }

        $matches = $this->matchingMessages(event: $eventOrFilter, filter: $filter);
        Assert::assertCount(
            0,
            $matches,
            sprintf('Mensagem com o evento "%s" foi transmitida e não deveria.', $eventOrFilter),
        );
    }

    /**
     * @param (callable(BroadcastMessage): bool)|null $filter
     */
    public function assertBroadcastedOn(string $channel, ?string $event = null, ?callable $filter = null): void
    {
        $matches = $this->matchingMessages(channel: $channel, event: $event, filter: $filter);

        Assert::assertGreaterThan(
            0,
            count($matches),
            sprintf(
                'Nenhuma mensagem%s foi transmitida no canal "%s".',
                $event !== null ? " ({$event})" : '',
                $channel,
            ),
        );
    }

    public function assertBroadcastedTimes(string|int $eventOrTimes, ?int $times = null): void
    {
        if (is_int($eventOrTimes)) {
            Assert::assertCount(
                $eventOrTimes,
                $this->messages,
                sprintf('Esperado %d mensagem(ns) transmitida(s), encontrado %d.', $eventOrTimes, count($this->messages)),
            );

            return;
        }

        if ($times === null) {
            throw new InvalidArgumentException('Expected count must be provided when filtering by event name.');
        }

        $actual = count($this->matchingMessages(event: $eventOrTimes));
        Assert::assertSame(
            $times,
            $actual,
            sprintf('Esperado %d transmissão(ões) do evento "%s", encontrado %d.', $times, $eventOrTimes, $actual),
        );
    }

    public function assertNothingBroadcasted(): void
    {
        Assert::assertSame([], $this->messages, 'Nenhuma mensagem deveria ter sido transmitida.');
    }

    /**
     * @return list<BroadcastMessage>
     */
    public function messages(?string $channel = null): array
    {
        if ($channel === null) {
            return $this->messages;
        }

        return $this->matchingMessages(channel: $channel);
    }

    public function reset(): void
    {
        $this->messages = [];
    }

    /**
     * @param (callable(BroadcastMessage): bool)|null $filter
     * @return list<BroadcastMessage>
     */
    private function matchingMessages(
        ?string $channel = null,
        ?string $event = null,
        ?callable $filter = null,
    ): array {
        $matches = [];

        foreach ($this->messages as $message) {
            if ($channel !== null && $message->channel !== $channel) {
                continue;
            }
            if ($event !== null && $message->event !== $event) {
                continue;
            }
            if ($filter !== null && !$filter($message)) {
                continue;
            }

            $matches[] = $message;
        }

        return $matches;
    }
}
