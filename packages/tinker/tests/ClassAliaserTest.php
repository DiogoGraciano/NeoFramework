<?php
declare(strict_types=1);

namespace NeoFramework\Tinker\Tests;

use NeoFramework\Tinker\ClassAliaser;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ClassAliaserTest extends TestCase
{
    private string $tempDir;

    /** @var list<ClassAliaser> */
    private array $aliasers = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neo-tinker-alias-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->aliasers as $aliaser) {
            $aliaser->unregister();
        }
        $this->aliasers = [];

        $this->removeDirectory($this->tempDir);
    }

    public function testItDiscoversUniqueShortClassNamesAndIgnoresAmbiguousOnes(): void
    {
        $modelsDir = $this->tempDir . '/App/Models';
        $servicesDir = $this->tempDir . '/App/Services';
        $enumsDir = $this->tempDir . '/App/Enums';
        $controllersDir = $this->tempDir . '/App/Controllers';

        $this->writePhpFile($modelsDir . '/Account.php', '<?php namespace App\Models; class Account {}');
        $this->writePhpFile($modelsDir . '/SharedEntity.php', '<?php namespace App\Models; class SharedEntity {}');
        $this->writePhpFile($servicesDir . '/SharedEntity.php', '<?php namespace App\Services; class SharedEntity {}');
        $this->writePhpFile($controllersDir . '/SharedEntity.php', '<?php namespace App\Controllers; class SharedEntity {}');
        $this->writePhpFile($servicesDir . '/Billing/InvoiceService.php', '<?php namespace App\Services\Billing; class InvoiceService {}');
        $this->writePhpFile($enumsDir . '/OrderStatus.php', '<?php namespace App\Enums; enum OrderStatus: string { case Pending = "pending"; }');
        $this->writePhpFile($modelsDir . '/invalid-name.php', '<?php // ignored');
        file_put_contents($modelsDir . '/notes.txt', 'ignored');

        $aliaser = $this->track(new ClassAliaser(projectRoot: $this->tempDir));

        self::assertSame([
            'Account' => 'App\\Models\\Account',
            'InvoiceService' => 'App\\Services\\Billing\\InvoiceService',
            'OrderStatus' => 'App\\Enums\\OrderStatus',
        ], $aliaser->aliases());

        self::assertSame('App\\Models\\Account', $aliaser->resolve('Account'));
        self::assertSame('App\\Models\\Account', $aliaser->resolve('\\Account'));
        self::assertSame('App\\Services\\Billing\\InvoiceService', $aliaser->resolve('InvoiceService'));
        self::assertNull($aliaser->resolve('SharedEntity'));
        self::assertNull($aliaser->resolve('DoesNotExist'));
    }

    public function testItRegistersIdempotentSplAutoloaderAndCreatesClassAliases(): void
    {
        $modelsDir = $this->tempDir . '/CustomModels';
        $enumsDir = $this->tempDir . '/CustomEnums';

        $this->writePhpFile(
            $modelsDir . '/AliasWidget.php',
            "<?php\nnamespace TinkerTest\\Models;\nclass AliasWidget { public function tag(): string { return 'widget'; } }\n"
        );
        $this->writePhpFile(
            $enumsDir . '/AliasColor.php',
            "<?php\nnamespace TinkerTest\\Enums;\nenum AliasColor: string { case Red = 'red'; }\n"
        );
        $this->writePhpFile(
            $modelsDir . '/AfterUnregisterWidget.php',
            "<?php\nnamespace TinkerTest\\Models;\nclass AfterUnregisterWidget {}\n"
        );

        $aliaser = $this->track(new ClassAliaser([
            $modelsDir => 'TinkerTest\\Models',
            $enumsDir => 'TinkerTest\\Enums\\',
        ]));

        $beforeCount = count(spl_autoload_functions());
        $aliaser->register();
        $afterFirstCount = count(spl_autoload_functions());
        $aliaser->register();
        $afterSecondCount = count(spl_autoload_functions());

        self::assertSame($beforeCount + 1, $afterFirstCount);
        self::assertSame($afterFirstCount, $afterSecondCount);

        self::assertTrue(class_exists('AliasWidget'));
        $widget = new \AliasWidget();
        self::assertInstanceOf('TinkerTest\\Models\\AliasWidget', $widget);
        self::assertSame('widget', $widget->tag());

        self::assertTrue(enum_exists('AliasColor'));
        self::assertSame('red', \AliasColor::Red->value);

        $aliaser->unregister();
        self::assertSame($beforeCount, count(spl_autoload_functions()));

        $aliaser->unregister();
        self::assertSame($beforeCount, count(spl_autoload_functions()));
        self::assertFalse(class_exists('AfterUnregisterWidget'));
    }

    public function testItDiscardsAmbiguousShortNamesAcrossSubdirectoriesWithinSamePrefix(): void
    {
        $servicesDir = $this->tempDir . '/Services';

        $this->writePhpFile($servicesDir . '/Auth/Client.php', '<?php namespace App\Services\Auth; class Client {}');
        $this->writePhpFile($servicesDir . '/Billing/Client.php', '<?php namespace App\Services\Billing; class Client {}');
        $this->writePhpFile($servicesDir . '/Billing/Gateway.php', '<?php namespace App\Services\Billing; class Gateway {}');

        $aliaser = $this->track(new ClassAliaser([
            $servicesDir => 'App\\Services\\',
        ]));

        self::assertSame([
            'Gateway' => 'App\\Services\\Billing\\Gateway',
        ], $aliaser->aliases());
        self::assertNull($aliaser->resolve('Client'));
    }

    public function testItHandlesMissingDirectoriesGracefully(): void
    {
        $aliaser = $this->track(new ClassAliaser([
            $this->tempDir . '/MissingDir' => 'App\\Missing\\',
        ]));

        self::assertSame([], $aliaser->aliases());
        self::assertNull($aliaser->resolve('Anything'));

        $beforeCount = count(spl_autoload_functions());
        $aliaser->register();
        self::assertSame($beforeCount + 1, count(spl_autoload_functions()));

        $aliaser->unregister();
        self::assertSame($beforeCount, count(spl_autoload_functions()));
    }

    private function track(ClassAliaser $aliaser): ClassAliaser
    {
        $this->aliasers[] = $aliaser;

        return $aliaser;
    }

    private function writePhpFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($path, $content);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($path);
    }
}
