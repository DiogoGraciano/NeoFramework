<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Tests;

use NeoFramework\Core\Template;
use NeoFramework\Core\Template\TemplateRenderer;
use NeoFramework\Core\Template\TokenKind;
use NeoFramework\Core\Template\TokenResolverInterface;
use NeoFramework\I18n\Loaders\ArrayCatalogLoader;
use NeoFramework\I18n\ProblemDetailsTranslator;
use NeoFramework\I18n\Template\TranslationTokenResolver;
use NeoFramework\I18n\Translator;
use PHPUnit\Framework\TestCase;

final class TemplateAndProblemDetailsTest extends TestCase
{
    private function makeTranslator(): Translator
    {
        return new Translator(new ArrayCatalogLoader([
            'pt-BR' => [
                'messages' => [
                    'welcome' => 'Olá, {name}!',
                    'html' => '<strong>Negrito</strong>',
                    'items' => '{count, plural, =0{Nenhum item} one{# item} other{# itens}}',
                    'positional' => 'Bem-vindo, {0}!',
                ],
                'errors' => [
                    'validation_failed' => 'Falha de validação',
                    'check_fields' => 'Verifique os campos enviados.',
                ],
                'validation' => [
                    'required' => 'O campo {field} é obrigatório.',
                    'email' => 'Informe um e-mail válido.',
                    'min_length' => 'Mínimo de {min} caracteres.',
                ],
            ],
            'en' => [
                'messages' => [
                    'welcome' => 'Hello, {name}!',
                ],
            ],
        ]), 'pt-BR', 'en');
    }

    public function testTranslationTokenResolverHandlesVariablesRawAndFallback(): void
    {
        $fallback = new class () implements TokenResolverInterface {
            public function resolveToken(array $token): string
            {
                return match ($token[1] ?? null) {
                    'user' => 'Ana',
                    default => '',
                };
            }
        };

        $resolver = new TranslationTokenResolver($this->makeTranslator(), $fallback);
        $renderer = new TemplateRenderer();

        $rendered = $renderer->render(
            '{trans.messages.html}|{!trans.messages.html}|{user}|{unknown}',
            [
                '{trans.messages.html}' => [TokenKind::VARIABLE, 'trans.messages.html'],
                '{!trans.messages.html}' => [TokenKind::RAW_VARIABLE, 'trans.messages.html'],
                '{user}' => [TokenKind::VARIABLE, 'user'],
                '{unknown}' => [TokenKind::VARIABLE, 'unknown'],
            ],
            $resolver
        );

        self::assertSame('&lt;strong&gt;Negrito&lt;/strong&gt;|<strong>Negrito</strong>|Ana|', $rendered);
    }

    public function testTranslationTokenResolverHandlesTransModifierAndHelper(): void
    {
        $resolver = new TranslationTokenResolver($this->makeTranslator());

        self::assertSame(
            'Olá, Maria!',
            $resolver->resolveToken([TokenKind::MODIFIER, 'messages.welcome', null, [['trans', ['name=Maria']]], false])
        );
        self::assertSame(
            'Hello, Maria!',
            $resolver->resolveToken([TokenKind::MODIFIER, 'messages.welcome', null, [['trans', ['name=Maria', 'en']]], false])
        );
        self::assertSame(
            '3 itens',
            $resolver->resolveToken([TokenKind::MODIFIER, 'messages.items', null, [['trans', ['count=3']]], false])
        );
        self::assertSame(
            'Bem-vindo, Lucas!',
            $resolver->resolveToken([TokenKind::MODIFIER, 'messages.positional', null, [['trans', ['Lucas']]], false])
        );
        self::assertSame(
            '<strong>Negrito</strong>',
            $resolver->resolveToken([TokenKind::MODIFIER, 'messages.html', null, [['trans', []], ['raw', []]], false])
        );
        self::assertSame(
            'Olá, João!',
            $resolver->translate('messages.welcome', ['name' => 'João'])
        );
    }

    public function testProblemDetailsTranslatorTranslatesPayloadAndPreservesMissingKeys(): void
    {
        $problemTranslator = new ProblemDetailsTranslator($this->makeTranslator());

        $payload = [
            'type' => 'https://neoframework.dev/problems/validation',
            'title' => 'errors.validation_failed',
            'status' => 422,
            'detail' => 'errors.check_fields',
            'instance' => '/users',
            'requestId' => 'req-42',
            'errors' => [
                'email' => ['validation.required', 'validation.email'],
                'password' => [
                    [
                        'message' => 'validation.min_length',
                        'params' => ['min' => 8],
                    ],
                ],
                'custom' => ['Untranslated raw error'],
            ],
        ];

        $translated = $problemTranslator->translate($payload);

        self::assertSame('https://neoframework.dev/problems/validation', $translated['type']);
        self::assertSame('Falha de validação', $translated['title']);
        self::assertSame(422, $translated['status']);
        self::assertSame('Verifique os campos enviados.', $translated['detail']);
        self::assertSame('/users', $translated['instance']);
        self::assertSame('req-42', $translated['requestId']);
        self::assertSame([
            'O campo email é obrigatório.',
            'Informe um e-mail válido.',
        ], $translated['errors']['email']);
        self::assertSame('Mínimo de 8 caracteres.', $translated['errors']['password'][0]['message']);
        self::assertSame(['Untranslated raw error'], $translated['errors']['custom']);
    }

    public function testProblemDetailsTranslatorSupportsKeyPrefix(): void
    {
        $problemTranslator = new ProblemDetailsTranslator($this->makeTranslator(), 'errors.');

        $translated = $problemTranslator->translate([
            'title' => 'validation_failed',
            'detail' => 'missing_detail',
            'status' => 422,
        ]);

        self::assertSame('Falha de validação', $translated['title']);
        self::assertSame('missing_detail', $translated['detail']);
    }

    public function testTranslationTokenResolverRespectsTemplateAutoEscapeAndVariableKeyLookup(): void
    {
        $file = sys_get_temp_dir() . '/neoi18n_tpl_' . bin2hex(random_bytes(6)) . '.html';
        file_put_contents($file, '<p>{KEY}</p><p>{NAME}</p>');

        try {
            $tpl = new Template($file, false, '', autoEscape: false);
            $tpl->KEY = 'messages.html';
            $tpl->NAME = 'Ana';

            $resolver = new TranslationTokenResolver($this->makeTranslator(), $tpl);

            // Inherits autoEscape=false from Template and resolves KEY variable for |trans
            self::assertSame(
                '<strong>Negrito</strong>',
                $resolver->resolveToken([TokenKind::MODIFIER, 'KEY', null, [['trans', []]], false])
            );
            self::assertSame(
                'Ana',
                $resolver->resolveToken([TokenKind::VARIABLE, 'NAME'])
            );
        } finally {
            @unlink($file);
        }
    }
}
