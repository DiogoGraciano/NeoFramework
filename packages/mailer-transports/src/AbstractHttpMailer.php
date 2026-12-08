<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Core\Mail\MailerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Base para mailers HTTP PSR-18 com normalização de destinatários e isolamento de estado entre envios.
 */
abstract class AbstractHttpMailer implements MailerInterface, ResettableInterface
{
    protected readonly ClientInterface $httpClient;
    private readonly string $defaultFromEmail;
    private readonly string $defaultFromName;

    /** @var list<MailRecipient> */
    private array $to = [];

    /** @var list<MailRecipient> */
    private array $cc = [];

    /** @var list<MailRecipient> */
    private array $bcc = [];

    private ?string $fromEmail = null;
    private ?string $fromName = null;

    public function __construct(
        string $defaultFromEmail = '',
        string $defaultFromName = '',
        ?ClientInterface $httpClient = null,
    ) {
        $trimmedFromEmail = trim($defaultFromEmail);
        $trimmedFromName = trim($defaultFromName);

        if (strpbrk($trimmedFromEmail, "\r\n\0") !== false || strpbrk($trimmedFromName, "\r\n\0") !== false) {
            throw new InvalidArgumentException('Default sender e-mail and name must not contain line breaks or null bytes.');
        }

        $this->defaultFromEmail = $trimmedFromEmail;
        $this->defaultFromName = $trimmedFromName;
        $this->httpClient = $httpClient ?? new GuzzleClient();
    }

    public function addEmail(...$emails): static
    {
        if ($emails === []) {
            return $this;
        }

        $this->to = [...$this->to, ...$this->normalizeRecipients($emails)];

        return $this;
    }

    public function addEmailCc(...$emails): static
    {
        if ($emails === []) {
            return $this;
        }

        $this->cc = [...$this->cc, ...$this->normalizeRecipients($emails)];

        return $this;
    }

    public function addEmailBcc(...$emails): static
    {
        if ($emails === []) {
            return $this;
        }

        $this->bcc = [...$this->bcc, ...$this->normalizeRecipients($emails)];

        return $this;
    }

    public function setFrom(string $email, string $nome = 'Site'): static
    {
        $recipient = new MailRecipient($email, $nome);
        $this->fromEmail = $recipient->email;
        $this->fromName = $recipient->name;

        return $this;
    }

    public function send(string $assunto, string $mensagem, bool $isHtml = false): bool
    {
        try {
            $fromEmail = $this->fromEmail ?? $this->defaultFromEmail;
            $fromName = $this->fromEmail !== null ? ($this->fromName ?? '') : $this->defaultFromName;

            if ($fromEmail === '') {
                throw new TransportException('Sender e-mail address (From) must be configured via constructor or setFrom().');
            }

            if ($this->to === []) {
                throw new TransportException('At least one recipient (To) is required.');
            }

            $payload = new MailPayload(
                fromEmail: $fromEmail,
                fromName: $fromName,
                to: $this->to,
                cc: $this->cc,
                bcc: $this->bcc,
                subject: $assunto,
                body: $mensagem,
                isHtml: $isHtml,
            );

            return $this->dispatchPayload($payload);
        } finally {
            $this->reset();
        }
    }

    public function reset(): void
    {
        $this->to = [];
        $this->cc = [];
        $this->bcc = [];
        $this->fromEmail = null;
        $this->fromName = null;
    }

    abstract protected function dispatchPayload(MailPayload $payload): bool;

    /**
     * @param list<MailRecipient> $recipients
     * @return list<string>
     */
    protected static function formatRecipients(array $recipients): array
    {
        return array_map(
            static fn (MailRecipient $recipient): string => $recipient->formatted(),
            $recipients,
        );
    }

    /**
     * @param array<string,mixed> $body
     */
    protected function encodeJson(string $provider, array $body): string
    {
        try {
            return json_encode($body, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new TransportException(
                sprintf('%s payload encoding failed: %s', $provider, $e->getMessage()),
                0,
                $provider,
                '',
                $e,
            );
        }
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     */
    protected function postJson(string $provider, string $url, array $body, array $headers = []): ResponseInterface
    {
        return $this->postRaw($provider, $url, $this->encodeJson($provider, $body), 'application/json', $headers);
    }

    /**
     * @param array<string,string> $fields
     * @param array<string,string> $headers
     */
    protected function postForm(string $provider, string $url, array $fields, array $headers = []): ResponseInterface
    {
        $encoded = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);

        return $this->postRaw($provider, $url, $encoded, 'application/x-www-form-urlencoded', $headers);
    }

    /**
     * @param array<string,string> $headers
     */
    protected function postRaw(
        string $provider,
        string $url,
        string $body,
        string $contentType,
        array $headers = [],
    ): ResponseInterface {
        $headers['Content-Type'] ??= $contentType;
        $headers['Accept'] ??= 'application/json';

        return $this->sendHttpRequest($provider, new Request('POST', $url, $headers, $body));
    }

    protected function sendHttpRequest(string $provider, RequestInterface $request): ResponseInterface
    {
        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (TransportException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TransportException(
                sprintf('%s transport request failed: %s', $provider, $e->getMessage()),
                0,
                $provider,
                '',
                $e,
            );
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw TransportException::fromHttpError($provider, $status, (string) $response->getBody());
        }

        return $response;
    }

    /**
     * @param array<int|string,mixed> $emails
     * @return list<MailRecipient>
     */
    private function normalizeRecipients(array $emails): array
    {
        $normalized = [];

        foreach ($emails as $item) {
            $normalized[] = $this->normalizeRecipient($item);
        }

        return $normalized;
    }

    private function normalizeRecipient(mixed $item): MailRecipient
    {
        if ($item instanceof MailRecipient) {
            return $item;
        }

        if (is_string($item)) {
            return new MailRecipient($item);
        }

        if (is_array($item)) {
            if (array_key_exists('email', $item)) {
                $email = $item['email'];
                $name = $item['name'] ?? '';
            } elseif (array_key_exists(0, $item)) {
                $email = $item[0];
                $name = $item[1] ?? '';
            } else {
                throw new InvalidArgumentException('Recipient array must contain an e-mail address at index 0 or key "email".');
            }

            if (!is_string($email)) {
                throw new InvalidArgumentException('Recipient e-mail address must be a string.');
            }

            if ($name !== '' && !is_string($name)) {
                throw new InvalidArgumentException('Recipient name must be a string.');
            }

            return new MailRecipient($email, $name);
        }

        throw new InvalidArgumentException('Recipient must be an e-mail string, [email, name] pair, or MailRecipient instance.');
    }
}
