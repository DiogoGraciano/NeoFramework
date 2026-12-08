<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use GuzzleHttp\Psr7\Request;
use JsonException;
use NeoFramework\Notifications\Exceptions\NotificationException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Helper interno compartilhado pelos canais e transportes HTTP baseados em PSR-18.
 *
 * @internal
 */
final class HttpPostClient
{
    /**
     * @param array<string,mixed> $payload
     * @param array<string,string> $headers
     */
    public static function postJson(
        ClientInterface $httpClient,
        string $url,
        array $payload,
        array $headers = [],
        string $context = 'HTTP notification',
    ): ResponseInterface {
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new NotificationException("Failed to encode {$context} JSON payload: " . $e->getMessage(), 0, $e);
        }

        $headers = self::ensureHeader($headers, 'Content-Type', 'application/json');

        return self::send($httpClient, 'POST', $url, $headers, $body, $context);
    }

    /**
     * @param array<string,string> $headers
     */
    public static function send(
        ClientInterface $httpClient,
        string $method,
        string $url,
        array $headers,
        string $body,
        string $context = 'HTTP notification',
    ): ResponseInterface {
        if ($url === '') {
            throw new NotificationException("Empty target URL for {$context}.");
        }

        $request = new Request($method, $url, $headers, $body);

        try {
            $response = $httpClient->sendRequest($request);
        } catch (NotificationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new NotificationException(
                sprintf('%s request to "%s" failed: %s', ucfirst($context), $url, $e->getMessage()),
                0,
                $e,
            );
        }

        $statusCode = $response->getStatusCode();
        if ($statusCode >= 400) {
            throw new NotificationException(
                sprintf('%s request to "%s" failed with HTTP status %d.', ucfirst($context), $url, $statusCode),
                $statusCode,
            );
        }

        return $response;
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    public static function ensureHeader(array $headers, string $name, string $value): array
    {
        $needle = strtolower($name);
        foreach ($headers as $key => $_) {
            if (strtolower($key) === $needle) {
                return $headers;
            }
        }

        $headers[$name] = $value;

        return $headers;
    }
}
