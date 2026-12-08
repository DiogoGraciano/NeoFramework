<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Tests;

use NeoFramework\I18n\LocaleNegotiator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocaleNegotiatorTest extends TestCase
{
    /** @return array<string, array{string|null, list<string>, string, string}> */
    public static function negotiateProvider(): array
    {
        return [
            'q-value ordering' => [
                'en-US;q=0.6, pt-BR;q=0.9, es;q=0.8',
                ['en-US', 'pt-BR', 'es'],
                'en-US',
                'pt-BR',
            ],
            'equal quality keeps header order' => [
                'es;q=0.8, fr;q=0.8',
                ['fr', 'es', 'en'],
                'en',
                'es',
            ],
            'normalizes underscore pt_BR' => [
                'pt_BR, en;q=0.5',
                ['en', 'pt-BR'],
                'en',
                'pt-BR',
            ],
            'regional tag falls back to primary language' => [
                'pt-BR, en;q=0.7',
                ['en', 'pt'],
                'en',
                'pt',
            ],
            'primary language matches regional supported locale' => [
                'pt, en;q=0.7',
                ['en', 'pt-BR'],
                'en',
                'pt-BR',
            ],
            'q=0 excludes language' => [
                'pt-BR;q=0, en;q=0.5',
                ['pt-BR', 'en'],
                'pt-BR',
                'en',
            ],
            'wildcard resolves to default' => [
                'fr;q=0.9, *;q=0.5',
                ['en', 'pt-BR'],
                'pt-BR',
                'pt-BR',
            ],
            'explicit higher-q language beats wildcard' => [
                '*;q=0.1, pt-BR;q=0.8',
                ['en', 'pt-BR'],
                'en',
                'pt-BR',
            ],
            'empty header returns default' => [
                '',
                ['en', 'pt-BR'],
                'pt-BR',
                'pt-BR',
            ],
            'null header returns default' => [
                null,
                ['en', 'pt-BR'],
                'en',
                'en',
            ],
            'invalid header tokens and qualities ignored' => [
                ';;;, ../etc, invalid@@tag, en;q=1.8, es;q=bad, pt_br;q=0.7',
                ['en', 'pt-BR', 'es'],
                'en',
                'pt-BR',
            ],
            'completely invalid header falls back to default' => [
                '123, ;;;, invalid@@header, fr;q=2.0',
                ['en', 'pt-BR'],
                'en',
                'en',
            ],
        ];
    }

    /** @param list<string> $supported */
    #[DataProvider('negotiateProvider')]
    public function testNegotiation(
        ?string $header,
        array $supported,
        string $default,
        string $expected,
    ): void {
        $negotiator = new LocaleNegotiator($supported, $default);

        self::assertSame($expected, $negotiator->negotiate($header));
    }

    public function testParsesQualityOrderCorrectly(): void
    {
        $negotiator = new LocaleNegotiator(['en', 'pt-BR']);
        $parsed = $negotiator->parse('fr;q=0.4, pt_br;q=0.9, en-us');

        self::assertSame([
            ['locale' => 'en-US', 'quality' => 1.0],
            ['locale' => 'pt-BR', 'quality' => 0.9],
            ['locale' => 'fr', 'quality' => 0.4],
        ], $parsed);
    }
}
