<?php
declare(strict_types=1);

namespace NeoFramework\Search\Engines;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use JsonException;
use NeoFramework\Search\SearchException;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * Helper HTTP interno para engines REST/JSON/NDJSON sobre PSR-18.
 *
 * @internal
 */
final class HttpSearchHelper
{
    public static function defaultClient(): ClientInterface
    {
        return new GuzzleClient([
            RequestOptions::HTTP_ERRORS => false,
        ]);
    }

    public static function normalizeBaseUrl(string $host, string $engineName): string
    {
        $normalized = rtrim(trim($host), '/');
        if ($normalized === '') {
            throw new InvalidArgumentException("{$engineName} host URL cannot be empty.");
        }

        return $normalized;
    }

    public static function encodeJson(mixed $payload, string $context): string
    {
        try {
            return json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new SearchException("{$context} JSON encoding failed: " . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param list<mixed> $lines
     */
    public static function encodeNdjson(array $lines, string $context): string
    {
        if ($lines === []) {
            return '';
        }

        $encodedLines = [];
        foreach ($lines as $line) {
            $encodedLines[] = self::encodeJson($line, $context);
        }

        return implode("\n", $encodedLines) . "\n";
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function decodeJson(string $rawBody, string $context): array
    {
        if (trim($rawBody) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new SearchException("{$context} JSON decoding failed: " . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new SearchException("{$context} response JSON must decode to an array.");
        }

        return $decoded;
    }

    /**
     * @param array<string, string> $headers
     * @return array<array-key, mixed>
     */
    public static function requestJson(
        ClientInterface $httpClient,
        string $method,
        string $url,
        array $headers = [],
        mixed $jsonBody = null,
        string $context = 'Search engine',
    ): array {
        $body = '';
        if ($jsonBody !== null) {
            $body = self::encodeJson($jsonBody, $context);
            $headers = self::ensureHeader($headers, 'Content-Type', 'application/json');
        }

        $headers = self::ensureHeader($headers, 'Accept', 'application/json');
        $rawResponse = self::send($httpClient, $method, $url, $headers, $body, $context);

        return self::decodeJson($rawResponse, $context);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function send(
        ClientInterface $httpClient,
        string $method,
        string $url,
        array $headers,
        string $body,
        string $context,
    ): string {
        $request = new Request($method, $url, $headers, $body);

        try {
            $response = $httpClient->sendRequest($request);
        } catch (SearchException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new SearchException(
                "{$context} request to '{$url}' failed: " . $exception->getMessage(),
                0,
                $exception,
            );
        }

        $statusCode = $response->getStatusCode();
        $responseBody = (string) $response->getBody();

        if ($statusCode < 200 || $statusCode >= 300) {
            $detail = self::extractErrorDetail($responseBody);
            $suffix = $detail !== '' ? ": {$detail}" : '';

            throw new SearchException(
                "{$context} request to '{$url}' failed with HTTP status {$statusCode}{$suffix}",
                $statusCode,
            );
        }

        return $responseBody;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function ensureHeader(array $headers, string $name, string $value): array
    {
        $needle = strtolower($name);
        foreach ($headers as $existingName => $_) {
            if (strtolower($existingName) === $needle) {
                return $headers;
            }
        }

        $headers[$name] = $value;

        return $headers;
    }

    private static function extractErrorDetail(string $body): string
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return '';
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            if (isset($decoded['message']) && is_string($decoded['message'])) {
                return $decoded['message'];
            }

            if (isset($decoded['error']['reason']) && is_string($decoded['error']['reason'])) {
                return $decoded['error']['reason'];
            }

            if (isset($decoded['error']) && is_string($decoded['error'])) {
                return $decoded['error'];
            }
        }

        return mb_substr($trimmed, 0, 200);
    }
}
