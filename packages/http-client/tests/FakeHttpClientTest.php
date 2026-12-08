<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Tests;

use NeoFramework\HttpClient\Exceptions\HttpRequestException;
use NeoFramework\HttpClient\HttpClient;
use NeoFramework\HttpClient\Testing\FakeHttpClient;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class FakeHttpClientTest extends TestCase
{
    public function testWildcardStubsAndCallableAndArrayResponses(): void
    {
        $fake = (new FakeHttpClient())->fake([
            'POST https://api.example.com/users' => static function (RequestInterface $request) {
                $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);

                return FakeHttpClient::json(['created' => $payload['name']], 201);
            },
            'https://api.example.com/users/*' => ['id' => 42, 'name' => 'Ana'],
            'api.example.com/ping' => 'pong',
        ]);

        $client = new HttpClient($fake);

        $created = $client->post('https://api.example.com/users', ['name' => 'Diogo']);
        self::assertSame(201, $created->status());
        self::assertSame(['created' => 'Diogo'], $created->json());

        $user = $client->get('https://api.example.com/users/42');
        self::assertSame(200, $user->status());
        self::assertSame(['id' => 42, 'name' => 'Ana'], $user->json());

        $ping = $client->get('https://api.example.com/ping');
        self::assertSame('pong', $ping->body());

        $fake->assertSentCount(3);
        $fake->assertSent(static fn (RequestInterface $req): bool => $req->getMethod() === 'POST');
        $fake->assertNotSent(static fn (RequestInterface $req): bool => $req->getMethod() === 'DELETE');
    }

    public function testSequenceAndPerUrlSequenceResponses(): void
    {
        $fake = (new FakeHttpClient())
            ->preventStrayRequests()
            ->fake([
                'https://api.example.com/retry' => [
                    FakeHttpClient::response('err', 503),
                    FakeHttpClient::json(['ok' => true]),
                ],
            ]);

        $client = new HttpClient($fake);

        self::assertSame(503, $client->get('https://api.example.com/retry')->status());
        self::assertSame(200, $client->get('https://api.example.com/retry')->status());

        $this->expectException(HttpRequestException::class);
        $client->get('https://api.example.com/retry');
    }

    public function testPreventStrayRequestsBlocksUnmatchedUrlsWithoutRecording(): void
    {
        $fake = (new FakeHttpClient())
            ->preventStrayRequests()
            ->fake(['https://allowed.example.com/*' => FakeHttpClient::response('ok')]);

        $client = new HttpClient($fake);

        try {
            $client->get('https://stray.example.com/hit');
            self::fail('Expected stray request exception.');
        } catch (HttpRequestException $exception) {
            self::assertStringContainsString('Stray HTTP request blocked', $exception->getMessage());
        }

        $fake->assertNothingSent();
    }

    public function testRecordedCapturesExceptionsAndAssertionsFailWhenExpected(): void
    {
        $fake = (new FakeHttpClient())->sequence([
            new RuntimeException('connection refused'),
            FakeHttpClient::response('ok'),
        ]);

        $client = new HttpClient($fake);

        try {
            $client->get('https://api.example.com/down');
        } catch (HttpRequestException) {
        }

        $client->get('https://api.example.com/up');

        $recorded = $fake->recorded();
        self::assertCount(2, $recorded);
        self::assertNull($recorded[0]['response']);
        self::assertInstanceOf(RuntimeException::class, $recorded[0]['exception']);
        self::assertSame(200, $recorded[1]['response']?->getStatusCode());
        self::assertNull($recorded[1]['exception']);

        $this->expectException(AssertionFailedError::class);
        $fake->assertNotSent(static fn (RequestInterface $req): bool => str_contains((string) $req->getUri(), '/up'));
    }
}
