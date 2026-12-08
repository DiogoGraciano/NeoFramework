<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use NeoFramework\Core\Auth\JwtService;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;
use Throwable;

/**
 * Broadcaster para hubs Mercure / FrankenPHP usando JWT HMAC via `JwtService`
 * (exige segredo com pelo menos 32 bytes) e HTTP POST PSR-18 `application/x-www-form-urlencoded`.
 */
final readonly class MercureBroadcaster implements BroadcasterInterface
{
    private JwtService $publisherJwt;
    private JwtService $subscriberJwt;
    private ClientInterface $httpClient;

    /**
     * @param JwtService|string      $publisherJwt           Instância `JwtService` ou segredo HMAC com >= 32 bytes
     * @param JwtService|string|null $subscriberJwt          Instância `JwtService` ou segredo >= 32 bytes (reutiliza `$publisherJwt` se null)
     * @param list<string>|null      $defaultPublishTopics   Claims `mercure.publish` fixas; quando null usa `[channel]`
     */
    public function __construct(
        private string $hubUrl,
        #[SensitiveParameter] JwtService|string $publisherJwt,
        #[SensitiveParameter] JwtService|string|null $subscriberJwt = null,
        ?ClientInterface $httpClient = null,
        private ?array $defaultPublishTopics = null,
        private int $publisherTokenTtlSeconds = 60,
        private string $publisherSubject = 'neoframework-publisher',
    ) {
        if ($hubUrl === '' || filter_var($hubUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException("Invalid Mercure hub URL '{$hubUrl}'.");
        }

        $scheme = parse_url($hubUrl, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            throw new InvalidArgumentException("Mercure hub URL must use http or https scheme: '{$hubUrl}'.");
        }

        if ($publisherTokenTtlSeconds < 1) {
            throw new InvalidArgumentException('Mercure publisher token TTL must be at least 1 second.');
        }

        if ($publisherSubject === '') {
            throw new InvalidArgumentException('Mercure publisher JWT subject cannot be empty.');
        }

        $this->publisherJwt = self::resolveJwtService($publisherJwt);
        $this->subscriberJwt = $subscriberJwt === null
            ? $this->publisherJwt
            : self::resolveJwtService($subscriberJwt);
        $this->httpClient = $httpClient ?? new GuzzleClient([RequestOptions::HTTP_ERRORS => false]);
    }

    public function publish(BroadcastMessage $message): void
    {
        $topics = $this->defaultPublishTopics ?? [$message->channel];

        $token = $this->publisherJwt->encode(
            subject: $this->publisherSubject,
            ttlSeconds: $this->publisherTokenTtlSeconds,
            claims: [
                'mercure' => [
                    'publish' => array_values($topics),
                ],
            ],
        );

        $fields = [
            'topic' => $message->channel,
            'data' => $message->toJsonPayload(),
            'type' => $message->event,
        ];

        if ($message->id !== null) {
            $fields['id'] = $message->id;
        }

        if ($message->isPrivate()) {
            $fields['private'] = 'on';
        }

        $request = new Request(
            method: 'POST',
            uri: $this->hubUrl,
            headers: [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            body: http_build_query($fields),
        );

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (Throwable $e) {
            throw new BroadcastException('Failed to publish broadcast to Mercure hub: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $body = (string) $response->getBody();
            throw new BroadcastException("Mercure hub returned HTTP {$status}" . ($body !== '' ? ": {$body}" : '.'));
        }
    }

    /**
     * Gera um JWT com a claim `mercure.subscribe` para clientes assinarem tópicos no hub.
     *
     * @param list<string>         $topics
     * @param array<string, mixed> $additionalClaims
     */
    public function subscriberToken(
        array $topics,
        int $ttlSeconds = 3600,
        string $subject = 'neoframework-subscriber',
        array $additionalClaims = [],
    ): string {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Mercure subscriber token TTL must be at least 1 second.');
        }

        if ($subject === '') {
            throw new InvalidArgumentException('Mercure subscriber JWT subject cannot be empty.');
        }

        $claims = $additionalClaims;
        $mercure = is_array($claims['mercure'] ?? null) ? $claims['mercure'] : [];
        $mercure['subscribe'] = array_values($topics);
        $claims['mercure'] = $mercure;

        return $this->subscriberJwt->encode(
            subject: $subject,
            ttlSeconds: $ttlSeconds,
            claims: $claims,
        );
    }

    public function hubUrl(): string
    {
        return $this->hubUrl;
    }

    private static function resolveJwtService(#[SensitiveParameter] JwtService|string $jwtOrSecret): JwtService
    {
        if ($jwtOrSecret instanceof JwtService) {
            return $jwtOrSecret;
        }

        if (strlen($jwtOrSecret) < 32) {
            throw new InvalidArgumentException('Mercure JWT secret must be at least 32 bytes long.');
        }

        return new JwtService($jwtOrSecret);
    }
}
