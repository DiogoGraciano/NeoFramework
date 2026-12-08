<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient;

/**
 * Mascara headers HTTP sensíveis antes de gravar logs ou emitir eventos.
 *
 * Evita que tokens Bearer, chaves de API ou cookies de sessão vazem para
 * coletores de log, spans ou listeners de observabilidade.
 */
final readonly class HeaderRedactor
{
    private const DEFAULT_SENSITIVE = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-auth-token',
    ];

    /** @var list<string> */
    private array $sensitiveHeaders;

    /**
     * @param list<string> $extraHeaders
     */
    public function __construct(
        array $extraHeaders = [],
        private string $replacement = '[REDACTED]',
    ) {
        $normalized = array_map(
            static fn (string $header): string => strtolower(trim($header)),
            $extraHeaders,
        );
        $filtered = array_filter($normalized, static fn (string $header): bool => $header !== '');

        $this->sensitiveHeaders = array_values(array_unique([
            ...self::DEFAULT_SENSITIVE,
            ...$filtered,
        ]));
    }

    /** @param list<string> $headers */
    public function withExtraHeaders(array $headers): self
    {
        return new self([...$this->sensitiveHeaders, ...$headers], $this->replacement);
    }

    public function isSensitive(string $name): bool
    {
        return in_array(strtolower(trim($name)), $this->sensitiveHeaders, true);
    }

    public function redactHeader(string $name, string $value): string
    {
        return $this->isSensitive($name) ? $this->replacement : $value;
    }

    /**
     * Mascara valores de headers sensíveis mantendo as chaves originais.
     *
     * @param array<string,array<int|string,string>|string> $headers
     * @return array<string,list<string>|string>
     */
    public function redact(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $value) {
            $key = (string) $name;

            if ($this->isSensitive($key)) {
                $redacted[$key] = is_array($value)
                    ? ($value === [] ? [] : [$this->replacement])
                    : $this->replacement;

                continue;
            }

            $redacted[$key] = is_array($value) ? array_values($value) : $value;
        }

        return $redacted;
    }
}
