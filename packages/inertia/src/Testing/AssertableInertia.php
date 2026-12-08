<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Testing;

use Closure;
use Countable;
use JsonException;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

/**
 * Helper fluente de asserções PHPUnit sobre respostas Inertia (JSON `X-Inertia` ou HTML `data-page`).
 */
final class AssertableInertia
{
    /**
     * @param array<string, mixed> $page
     */
    private function __construct(
        private readonly array $page,
    ) {
    }

    public static function fromResponse(ResponseInterface $response): self
    {
        $bodyStream = $response->getBody();
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }
        $body = (string) $bodyStream;

        $isJson = strtolower($response->getHeaderLine('X-Inertia')) === 'true'
            || str_contains(strtolower($response->getHeaderLine('Content-Type')), 'application/json');

        if ($isJson) {
            $decoded = self::decodeJson($body, 'Inertia JSON response');

            return self::fromPage($decoded);
        }

        $rawPage = self::extractDataPageAttribute($body);
        if ($rawPage === null) {
            Assert::fail('Response is neither an Inertia JSON response nor an HTML response with a data-page attribute.');
        }

        $json = html_entity_decode($rawPage, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = self::decodeJson($json, 'HTML data-page attribute');

        return self::fromPage($decoded);
    }

    /**
     * @param array<string, mixed> $page
     */
    public static function fromPage(array $page): self
    {
        Assert::assertArrayHasKey('component', $page, 'Inertia payload missing "component".');
        Assert::assertIsString($page['component'], 'Inertia payload "component" must be a string.');
        Assert::assertArrayHasKey('props', $page, 'Inertia payload missing "props".');
        Assert::assertIsArray($page['props'], 'Inertia payload "props" must be an array.');
        Assert::assertArrayHasKey('url', $page, 'Inertia payload missing "url".');
        Assert::assertIsString($page['url'], 'Inertia payload "url" must be a string.');
        Assert::assertArrayHasKey('version', $page, 'Inertia payload missing "version".');
        Assert::assertIsString($page['version'], 'Inertia payload "version" must be a string.');

        return new self($page);
    }

    public function component(string $expected): self
    {
        Assert::assertSame($expected, $this->page['component'], 'Unexpected Inertia component.');

        return $this;
    }

    public function url(string $expected): self
    {
        Assert::assertSame($expected, $this->page['url'], 'Unexpected Inertia URL.');

        return $this;
    }

    public function version(string $expected): self
    {
        Assert::assertSame($expected, $this->page['version'], 'Unexpected Inertia version.');

        return $this;
    }

    public function has(string $key, ?int $count = null): self
    {
        [$found, $value] = $this->resolvePath($key);
        Assert::assertTrue($found, "Expected Inertia prop [{$key}] to exist.");

        if ($count !== null) {
            Assert::assertTrue(
                is_array($value) || $value instanceof Countable,
                "Expected Inertia prop [{$key}] to be countable.",
            );
            Assert::assertCount($count, $value, "Expected Inertia prop [{$key}] to have count {$count}.");
        }

        return $this;
    }

    public function missing(string $key): self
    {
        [$found] = $this->resolvePath($key);
        Assert::assertFalse($found, "Expected Inertia prop [{$key}] to be missing.");

        return $this;
    }

    public function where(string $key, mixed $expected): self
    {
        [$found, $actual] = $this->resolvePath($key);
        Assert::assertTrue($found, "Expected Inertia prop [{$key}] to exist.");

        if ($expected instanceof Closure) {
            Assert::assertTrue(
                (bool) $expected($actual),
                "Expected Inertia prop [{$key}] to satisfy the predicate.",
            );

            return $this;
        }

        Assert::assertSame($expected, $actual, "Expected Inertia prop [{$key}] to match expected value.");

        return $this;
    }

    public function count(string $key, int $expected): self
    {
        return $this->has($key, $expected);
    }

    public function hasDeferred(string $key, string $group = 'default'): self
    {
        $deferred = $this->deferredProps();
        Assert::assertArrayHasKey($group, $deferred, "Expected Inertia deferredProps group [{$group}] to exist.");
        Assert::assertContains($key, $deferred[$group], "Expected prop [{$key}] in deferredProps group [{$group}].");

        return $this;
    }

    public function hasMerge(string $key): self
    {
        Assert::assertContains($key, $this->mergeProps(), "Expected prop [{$key}] in Inertia mergeProps.");

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function props(): array
    {
        /** @var array<string, mixed> */
        return $this->page['props'];
    }

    public function prop(string $key, mixed $default = null): mixed
    {
        [$found, $value] = $this->resolvePath($key);

        return $found ? $value : $default;
    }

    /**
     * @return array<string, list<string>>
     */
    public function deferredProps(): array
    {
        if (!isset($this->page['deferredProps']) || !is_array($this->page['deferredProps'])) {
            return [];
        }

        /** @var array<string, list<string>> */
        return $this->page['deferredProps'];
    }

    /**
     * @return list<string>
     */
    public function mergeProps(): array
    {
        if (!isset($this->page['mergeProps']) || !is_array($this->page['mergeProps'])) {
            return [];
        }

        /** @var list<string> */
        return array_values($this->page['mergeProps']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->page;
    }

    /**
     * @return array{0: bool, 1: mixed}
     */
    private function resolvePath(string $key): array
    {
        $props = $this->props();
        if (array_key_exists($key, $props)) {
            return [true, $props[$key]];
        }

        $current = $props;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return [false, null];
            }

            $current = $current[$segment];
        }

        return [true, $current];
    }

    private static function extractDataPageAttribute(string $html): ?string
    {
        if (preg_match('/\bdata-page="([^"]*)"/', $html, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match("/\bdata-page='([^']*)'/", $html, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(string $json, string $context): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            Assert::fail("Failed to decode {$context}: {$exception->getMessage()}");
        }

        Assert::assertIsArray($decoded, "Decoded {$context} must be an object/array.");

        /** @var array<string, mixed> */
        return $decoded;
    }
}
