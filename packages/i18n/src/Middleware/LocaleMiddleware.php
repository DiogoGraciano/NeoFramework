<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Middleware;

use NeoFramework\I18n\LocaleNegotiator;
use NeoFramework\I18n\LocaleTag;
use NeoFramework\I18n\TranslatorInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** PSR-15 middleware that resolves request locale, updates Translator, and emits Content-Language. */
final class LocaleMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private readonly array $supportedLocales;

    /** @param list<string> $supportedLocales */
    public function __construct(
        private readonly TranslatorInterface $translator,
        array $supportedLocales = [],
        private readonly ?LocaleNegotiator $negotiator = null,
        private readonly ?string $queryParam = 'lang',
        private readonly ?string $headerName = 'X-Locale',
        private readonly ?string $cookieName = 'locale',
        private readonly bool $useAcceptLanguage = true,
    ) {
        $normalized = [];
        foreach ($supportedLocales as $locale) {
            $tag = LocaleTag::tryNormalize($locale);
            if ($tag !== null && !in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        $this->supportedLocales = $normalized;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $previousLocale = $this->translator->locale();
        $resolvedLocale = $this->resolveLocale($request, $previousLocale);

        $this->translator->setLocale($resolvedLocale);

        try {
            $response = $handler->handle($request);
        } finally {
            $this->translator->setLocale($previousLocale);
        }

        return $response->withHeader('Content-Language', $resolvedLocale);
    }

    private function resolveLocale(ServerRequestInterface $request, string $currentLocale): string
    {
        $supported = $this->effectiveSupportedLocales();
        $default = $this->resolveDefaultLocale($supported, $currentLocale);

        foreach ($this->explicitCandidates($request) as $candidate) {
            $matched = $this->matchCandidate($candidate, $supported);
            if ($matched !== null) {
                return $matched;
            }
        }

        if ($this->useAcceptLanguage) {
            $acceptLanguage = $request->getHeaderLine('Accept-Language');
            if ($acceptLanguage !== '') {
                $negotiator = $this->negotiator ?? new LocaleNegotiator($supported, $default);

                return $negotiator->negotiate(
                    $acceptLanguage,
                    $supported !== [] ? $supported : null,
                    $default,
                );
            }
        }

        return $default;
    }

    /** @return list<string> */
    private function explicitCandidates(ServerRequestInterface $request): array
    {
        $candidates = [];

        if ($this->queryParam !== null && $this->queryParam !== '') {
            $query = $request->getQueryParams()[$this->queryParam] ?? null;
            if (is_string($query) && trim($query) !== '') {
                $candidates[] = $query;
            }
        }

        if ($this->headerName !== null && $this->headerName !== '') {
            $header = $request->getHeaderLine($this->headerName);
            if (trim($header) !== '') {
                $candidates[] = $header;
            }
        }

        if ($this->cookieName !== null && $this->cookieName !== '') {
            $cookie = $request->getCookieParams()[$this->cookieName] ?? null;
            if (is_string($cookie) && trim($cookie) !== '') {
                $candidates[] = $cookie;
            }
        }

        return $candidates;
    }

    /** @param list<string> $supported */
    private function matchCandidate(string $candidate, array $supported): ?string
    {
        $normalized = LocaleTag::tryNormalize($candidate);
        if ($normalized === null) {
            return null;
        }

        if ($supported === []) {
            return $normalized;
        }

        return LocaleNegotiator::matchSupported($normalized, $supported);
    }

    /** @return list<string> */
    private function effectiveSupportedLocales(): array
    {
        if ($this->supportedLocales !== []) {
            return $this->supportedLocales;
        }

        return $this->negotiator?->supportedLocales() ?? [];
    }

    /** @param list<string> $supported */
    private function resolveDefaultLocale(array $supported, string $currentLocale): string
    {
        if ($supported === []) {
            return $this->negotiator?->defaultLocale() ?? $currentLocale;
        }

        if ($this->negotiator !== null) {
            $negotiatorDefault = $this->negotiator->defaultLocale();
            $matched = LocaleNegotiator::matchSupported($negotiatorDefault, $supported);
            if ($matched !== null) {
                return $matched;
            }
        }

        $matchedCurrent = LocaleNegotiator::matchSupported($currentLocale, $supported);
        if ($matchedCurrent !== null) {
            return $matchedCurrent;
        }

        $matchedFallback = LocaleNegotiator::matchSupported($this->translator->fallbackLocale(), $supported);

        return $matchedFallback ?? $supported[0];
    }
}
