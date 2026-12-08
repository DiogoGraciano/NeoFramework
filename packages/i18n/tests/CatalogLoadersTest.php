<?php
declare(strict_types=1);

namespace NeoFramework\I18n\Tests;

use InvalidArgumentException;
use JsonException;
use NeoFramework\I18n\Loaders\ArrayCatalogLoader;
use NeoFramework\I18n\Loaders\JsonFileCatalogLoader;
use NeoFramework\I18n\Loaders\PhpFileCatalogLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stringable;
use UnexpectedValueException;

final class CatalogLoadersTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/neoi18n_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->tempDir);
        parent::tearDown();
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }

    public function testArrayCatalogLoaderFlattensNestedArraysAndNormalizesLocale(): void
    {
        $stringable = new class () implements Stringable {
            public function __toString(): string
            {
                return 'Texto';
            }
        };

        $loader = new ArrayCatalogLoader([
            'pt_BR' => [
                'auth' => [
                    'failed' => 'Credenciais inválidas.',
                    'nested' => ['attempts' => 3, 'active' => true, 'obj' => $stringable],
                ],
                'flat.key' => 'Valor direto',
            ],
        ]);

        $loaded = $loader->load('pt-BR');
        self::assertSame([
            'auth.failed' => 'Credenciais inválidas.',
            'auth.nested.attempts' => '3',
            'auth.nested.active' => 'true',
            'auth.nested.obj' => 'Texto',
            'flat.key' => 'Valor direto',
        ], $loaded);

        self::assertSame([], $loader->load('fr'));
    }

    public function testPhpFileCatalogLoaderPrefixesByFilenameAndFlattens(): void
    {
        mkdir($this->tempDir . '/pt-BR', 0777, true);
        file_put_contents($this->tempDir . '/pt-BR/messages.php', "<?php\nreturn ['welcome' => 'Olá!', 'nested' => ['bye' => 'Tchau']];\n");
        file_put_contents($this->tempDir . '/pt-BR/auth.php', "<?php\nreturn ['failed' => 'Falhou'];\n");

        $loader = new PhpFileCatalogLoader($this->tempDir);
        $loaded = $loader->load('pt-BR');

        self::assertSame([
            'auth.failed' => 'Falhou',
            'messages.welcome' => 'Olá!',
            'messages.nested.bye' => 'Tchau',
        ], $loaded);
        self::assertSame([], $loader->load('es'));
    }

    public function testPhpFileCatalogLoaderRejectsInvalidReturnValue(): void
    {
        mkdir($this->tempDir . '/en', 0777, true);
        file_put_contents($this->tempDir . '/en/broken.php', "<?php\nreturn 'not-an-array';\n");

        $loader = new PhpFileCatalogLoader($this->tempDir);
        $this->expectException(UnexpectedValueException::class);
        $loader->load('en');
    }

    public function testJsonFileCatalogLoaderLoadsRootAndSubdirectoryFiles(): void
    {
        file_put_contents(
            $this->tempDir . '/pt-BR.json',
            json_encode(['welcome' => 'Bem-vindo', 'nav' => ['home' => 'Início']], JSON_THROW_ON_ERROR)
        );
        mkdir($this->tempDir . '/pt-BR', 0777, true);
        file_put_contents(
            $this->tempDir . '/pt-BR/validation.json',
            json_encode(['required' => 'Campo obrigatório', 'string' => ['min' => 'Muito curto']], JSON_THROW_ON_ERROR)
        );

        $loader = new JsonFileCatalogLoader($this->tempDir);
        $loaded = $loader->load('pt-BR');

        self::assertSame([
            'welcome' => 'Bem-vindo',
            'nav.home' => 'Início',
            'validation.required' => 'Campo obrigatório',
            'validation.string.min' => 'Muito curto',
        ], $loaded);
        self::assertSame([], $loader->load('de'));
    }

    public function testJsonFileCatalogLoaderSupportsUnprefixedDomainFilesWhenDisabled(): void
    {
        mkdir($this->tempDir . '/en', 0777, true);
        file_put_contents(
            $this->tempDir . '/en/extra.json',
            json_encode(['greeting' => 'Hi there'], JSON_THROW_ON_ERROR)
        );

        $loader = new JsonFileCatalogLoader($this->tempDir, prefixDomainFiles: false);
        self::assertSame(['greeting' => 'Hi there'], $loader->load('en'));
    }

    public function testJsonFileCatalogLoaderThrowsOnInvalidJson(): void
    {
        file_put_contents($this->tempDir . '/en.json', '{invalid');

        $loader = new JsonFileCatalogLoader($this->tempDir);
        $this->expectException(JsonException::class);
        $loader->load('en');
    }

    /** @return array<string, array{string}> */
    public static function invalidPathLocaleProvider(): array
    {
        return [
            'dot-dot' => ['..'],
            'parent escape' => ['../secret'],
            'nested slash' => ['en/../../etc'],
            'backslash' => ['en\\..\\secret'],
            'null byte' => ["en\0"],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidPathLocaleProvider')]
    public function testFileLoadersRejectPathTraversal(string $maliciousLocale): void
    {
        $phpLoader = new PhpFileCatalogLoader($this->tempDir);
        $jsonLoader = new JsonFileCatalogLoader($this->tempDir);

        try {
            $phpLoader->load($maliciousLocale);
            self::fail('Expected PhpFileCatalogLoader to reject invalid locale.');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->expectException(InvalidArgumentException::class);
        $jsonLoader->load($maliciousLocale);
    }
}
