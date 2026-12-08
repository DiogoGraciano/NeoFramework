<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Tests;

use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\I18n\Loaders\ArrayCatalogLoader;
use NeoFramework\I18n\LocaleNegotiator;
use NeoFramework\I18n\Middleware\LocaleMiddleware;
use NeoFramework\I18n\Translator;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class LocaleMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        parent::tearDown();
    }

    private function makeTranslator(): Translator
    {
        return new Translator(new ArrayCatalogLoader([
            'en' => ['hello' => 'Hello'],
            'pt-BR' => ['hello' => 'Olá'],
            'es' => ['hello' => 'Hola'],
        ]), 'en');
    }

    private function recordingHandler(Translator $translator): RequestHandlerInterface
    {
        return new class ($translator) implements RequestHandlerInterface {
            public function __construct(private readonly Translator $translator)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->json([
                    'locale' => $this->translator->locale(),
                    'hello' => $this->translator->trans('hello'),
                ]);
            }
        };
    }

    public function testQueryParameterOverridesOtherSources(): void
    {
        $translator = $this->makeTranslator();
        $middleware = new LocaleMiddleware($translator, ['en', 'pt-BR', 'es']);

        $request = (new Request('GET', '/items', ['X-Locale' => 'es', 'Accept-Language' => 'en']))
            ->withQueryParams(['lang' => 'pt_BR'])
            ->withCookieParams(['locale' => 'es']);

        $response = $middleware->process($request, $this->recordingHandler($translator));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('pt-BR', $response->getHeaderLine('Content-Language'));
        self::assertSame(['locale' => 'pt-BR', 'hello' => 'Olá'], $payload);
        self::assertSame('en', $translator->locale());
    }

    public function testHeaderAndCookieAndAcceptLanguagePrecedence(): void
    {
        $translator = $this->makeTranslator();
        $middleware = new LocaleMiddleware(
            $translator,
            ['en', 'pt-BR', 'es'],
            new LocaleNegotiator(['en', 'pt-BR', 'es'], 'en'),
        );

        // Unsupported query falls back to valid X-Locale header
        $headerRequest = (new Request('GET', '/items', ['X-Locale' => 'es', 'Accept-Language' => 'pt-BR']))
            ->withQueryParams(['lang' => 'fr']);
        $headerResponse = $middleware->process($headerRequest, $this->recordingHandler($translator));
        self::assertSame('es', $headerResponse->getHeaderLine('Content-Language'));

        // Malicious query and missing header fall back to cookie
        $cookieRequest = (new Request('GET', '/items', ['Accept-Language' => 'en']))
            ->withQueryParams(['lang' => '../etc'])
            ->withCookieParams(['locale' => 'pt-BR']);
        $cookieResponse = $middleware->process($cookieRequest, $this->recordingHandler($translator));
        self::assertSame('pt-BR', $cookieResponse->getHeaderLine('Content-Language'));

        // Accept-Language negotiation when no explicit override matches
        $acceptRequest = new Request('GET', '/items', ['Accept-Language' => 'fr;q=0.9, pt-BR;q=0.7']);
        $acceptResponse = $middleware->process($acceptRequest, $this->recordingHandler($translator));
        self::assertSame('pt-BR', $acceptResponse->getHeaderLine('Content-Language'));
    }

    public function testEmptySupportedLocalesAcceptsAnyValidTag(): void
    {
        $translator = $this->makeTranslator();
        $middleware = new LocaleMiddleware($translator);

        $request = (new Request('GET', '/items'))->withQueryParams(['lang' => 'fr_CA']);
        $response = $middleware->process($request, $this->recordingHandler($translator));

        self::assertSame('fr-CA', $response->getHeaderLine('Content-Language'));
        self::assertSame('en', $translator->locale());
    }

    public function testConfigurableSourceNamesAndDisabledAcceptLanguage(): void
    {
        $translator = $this->makeTranslator();
        $middleware = new LocaleMiddleware(
            translator: $translator,
            supportedLocales: ['en', 'pt-BR', 'es'],
            queryParam: 'hl',
            headerName: 'X-Custom-Lang',
            cookieName: 'app_locale',
            useAcceptLanguage: false,
        );

        // Standard query/header are ignored when customized, and Accept-Language is disabled
        $ignoredRequest = (new Request('GET', '/items', ['X-Locale' => 'es', 'Accept-Language' => 'pt-BR']))
            ->withQueryParams(['lang' => 'pt-BR']);
        $ignoredResponse = $middleware->process($ignoredRequest, $this->recordingHandler($translator));
        self::assertSame('en', $ignoredResponse->getHeaderLine('Content-Language'));

        // Custom query param and header work
        $customHeaderRequest = new Request('GET', '/items', ['X-Custom-Lang' => 'es']);
        $customHeaderResponse = $middleware->process($customHeaderRequest, $this->recordingHandler($translator));
        self::assertSame('es', $customHeaderResponse->getHeaderLine('Content-Language'));

        $customQueryRequest = (new Request('GET', '/items'))->withQueryParams(['hl' => 'pt_BR']);
        $customQueryResponse = $middleware->process($customQueryRequest, $this->recordingHandler($translator));
        self::assertSame('pt-BR', $customQueryResponse->getHeaderLine('Content-Language'));
    }

    public function testRestoresLocaleEvenWhenHandlerThrows(): void
    {
        $translator = $this->makeTranslator();
        $middleware = new LocaleMiddleware($translator, ['en', 'pt-BR']);

        $throwingHandler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('boom');
            }
        };

        $request = (new Request('GET', '/fail'))->withQueryParams(['lang' => 'pt-BR']);

        try {
            $middleware->process($request, $throwingHandler);
            self::fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }

        self::assertSame('en', $translator->locale());
    }

    public function testRequestScopeIsolationAcrossSequentialRequests(): void
    {
        $translator = $this->makeTranslator();
        $middleware = new LocaleMiddleware($translator, ['en', 'pt-BR', 'es']);

        $scope1 = new RequestScope();
        RequestScopeContext::enter($scope1);
        try {
            $req1 = new Request('GET', '/one', ['Accept-Language' => 'pt-BR']);
            $res1 = $middleware->process($req1, $this->recordingHandler($translator));
            self::assertSame('pt-BR', $res1->getHeaderLine('Content-Language'));
        } finally {
            $scope1->reset();
            RequestScopeContext::leave($scope1);
        }

        $scope2 = new RequestScope();
        RequestScopeContext::enter($scope2);
        try {
            $req2 = new Request('GET', '/two');
            $res2 = $middleware->process($req2, $this->recordingHandler($translator));
            self::assertSame('en', $res2->getHeaderLine('Content-Language'));
            $payload = json_decode((string) $res2->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['locale' => 'en', 'hello' => 'Hello'], $payload);
        } finally {
            $scope2->reset();
            RequestScopeContext::leave($scope2);
        }
    }
}
