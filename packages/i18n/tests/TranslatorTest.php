<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Tests;

use DateTimeImmutable;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\I18n\CatalogLoaderInterface;
use NeoFramework\I18n\Loaders\ArrayCatalogLoader;
use NeoFramework\I18n\Translator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranslatorTest extends TestCase
{
    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        parent::tearDown();
    }

    /** @return array<string, array{int, string, string}> */
    public static function pluralProvider(): array
    {
        return [
            'pt-BR zero' => [0, 'pt-BR', 'Nenhum item'],
            'pt-BR one' => [1, 'pt-BR', '1 item'],
            'pt-BR many' => [5, 'pt-BR', '5 itens'],
            'en zero' => [0, 'en', 'No items'],
            'en one' => [1, 'en', '1 item'],
            'en many' => [4, 'en', '4 items'],
        ];
    }

    #[DataProvider('pluralProvider')]
    public function testIcuPluralization(int $count, string $locale, string $expected): void
    {
        $translator = new Translator(new ArrayCatalogLoader([
            'pt-BR' => [
                'cart' => [
                    'items' => '{count, plural, =0{Nenhum item} one{# item} other{# itens}}',
                ],
            ],
            'en' => [
                'cart' => [
                    'items' => '{count, plural, =0{No items} one{# item} other{# items}}',
                ],
            ],
        ]), 'en');

        self::assertSame($expected, $translator->trans('cart.items', ['count' => $count], $locale));
    }

    public function testIcuDateAndNumberFormatting(): void
    {
        $translator = new Translator(new ArrayCatalogLoader([
            'en-US' => [
                'summary' => 'Total {amount, number, integer} on {when, date, short}',
            ],
        ]), 'en-US');

        $result = $translator->trans('summary', [
            'amount' => 1500,
            'when' => new DateTimeImmutable('2026-03-10 12:00:00', new \DateTimeZone('UTC')),
        ]);

        self::assertStringContainsString('Total 1,500 on ', $result);
    }

    public function testPlaceholderInterpolationSupportsIcuColonAndDottedKeys(): void
    {
        $translator = new Translator(new ArrayCatalogLoader([
            'pt-BR' => [
                'brace' => 'Olá, {name}!',
                'colon' => 'Bem-vindo, :name às 10:30!',
                'dotted' => 'Usuário: {user.name} (:user.role)',
            ],
        ]), 'pt-BR');

        self::assertSame('Olá, Ana!', $translator->trans('brace', ['name' => 'Ana']));
        self::assertSame('Bem-vindo, Diogo às 10:30!', $translator->trans('colon', ['name' => 'Diogo']));
        self::assertSame('Usuário: Carla (admin)', $translator->trans('dotted', ['user.name' => 'Carla', 'user.role' => 'admin']));
    }

    public function testRegionalFallbackChainAndNormalization(): void
    {
        $translator = new Translator(new ArrayCatalogLoader([
            'pt-BR' => ['only_br' => 'Brasil'],
            'pt' => ['only_pt' => 'Português'],
            'en' => ['only_en' => 'English', 'only_pt' => 'English PT'],
        ]), 'pt_BR', 'en');

        self::assertSame('pt-BR', $translator->locale());
        self::assertSame('en', $translator->fallbackLocale());
        self::assertSame('Brasil', $translator->trans('only_br'));
        self::assertSame('Português', $translator->trans('only_pt'));
        self::assertSame('English', $translator->trans('only_en'));
    }

    public function testMissingKeysReturnKeyAndHasMatchesResolution(): void
    {
        $translator = new Translator(new ArrayCatalogLoader([
            'pt' => ['known' => 'Conhecido'],
            'en' => ['fallback_only' => 'Fallback'],
        ]), 'pt-BR', 'en');

        self::assertTrue($translator->has('known'));
        self::assertTrue($translator->has('fallback_only'));
        self::assertFalse($translator->has('missing.key'));
        self::assertSame('missing.key', $translator->trans('missing.key', ['name' => 'Ana']));
    }

    public function testCatalogsAreCachedPerLocale(): void
    {
        $countingLoader = new class () implements CatalogLoaderInterface {
            /** @var array<string, int> */
            public array $loads = [];

            public function load(string $locale): array
            {
                $this->loads[$locale] = ($this->loads[$locale] ?? 0) + 1;

                return $locale === 'en' ? ['hello' => 'Hello'] : [];
            }
        };

        $translator = new Translator($countingLoader, 'pt-BR', 'en');
        self::assertSame('Hello', $translator->trans('hello'));
        self::assertSame('Hello', $translator->trans('hello'));
        self::assertTrue($translator->has('hello'));

        self::assertSame(1, $countingLoader->loads['pt-BR'] ?? 0);
        self::assertSame(1, $countingLoader->loads['pt'] ?? 0);
        self::assertSame(1, $countingLoader->loads['en'] ?? 0);
    }

    public function testRequestScopeIsolationAndResettableBehavior(): void
    {
        $translator = new Translator(new ArrayCatalogLoader([
            'en' => ['hello' => 'Hello'],
            'pt-BR' => ['hello' => 'Olá'],
            'es' => ['hello' => 'Hola'],
        ]), 'en');

        self::assertInstanceOf(ResettableInterface::class, $translator);

        // CLI mode uses instance property and resets cleanly
        $translator->setLocale('es');
        self::assertSame('es', $translator->locale());
        self::assertSame('Hola', $translator->trans('hello'));

        // Request 1 scope must start at defaultLocale and isolate its own locale
        $scope1 = new RequestScope();
        RequestScopeContext::enter($scope1);
        try {
            self::assertSame('en', $translator->locale());
            $translator->setLocale('pt_BR');
            self::assertSame('pt-BR', $translator->locale());
            self::assertSame('pt-BR', $scope1->get('neoframework.i18n.locale'));
            self::assertSame('Olá', $translator->trans('hello'));
        } finally {
            $scope1->reset();
            RequestScopeContext::leave($scope1);
        }

        // Request 2 scope must not see Request 1's locale
        $scope2 = new RequestScope();
        RequestScopeContext::enter($scope2);
        try {
            self::assertSame('en', $translator->locale());
            self::assertSame('Hello', $translator->trans('hello'));
        } finally {
            $scope2->reset();
            RequestScopeContext::leave($scope2);
        }

        // Outside scope, CLI locale was preserved until reset()
        self::assertSame('es', $translator->locale());
        $translator->reset();
        self::assertSame('en', $translator->locale());
    }
}
