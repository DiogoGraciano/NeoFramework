<?php
declare(strict_types=1);

namespace NeoFramework\Tinker\Tests;

use Ahc\Cli\Application;
use NeoFramework\Core\Commands\ExitCode;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Container;
use NeoFramework\Core\Support\ProjectRoot;
use NeoFramework\Tinker\ClassAliaser;
use NeoFramework\Tinker\NativePhpShell;
use NeoFramework\Tinker\PsyShShell;
use NeoFramework\Tinker\ShellInterface;
use NeoFramework\Tinker\TinkerCommand;
use NeoFramework\Tinker\TinkerContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Stringable;

final class NativePhpShellAndCommandTest extends TestCase
{
    private string $tempDir;

    /** @var list<ClassAliaser> */
    private array $aliasers = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neo-tinker-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->aliasers as $aliaser) {
            $aliaser->unregister();
        }
        $this->aliasers = [];
        ProjectRoot::set(null);

        $this->removeDirectory($this->tempDir);
    }

    /**
     * @return iterable<string, array{code:string,expectedOutput:string}>
     */
    public static function provideExecutionCases(): iterable
    {
        yield 'simple arithmetic expression' => [
            'code' => '1 + 2',
            'expectedOutput' => "=> 3\n",
        ];
        yield 'expression with trailing semicolon' => [
            'code' => '6 * 7;',
            'expectedOutput' => "=> 42\n",
        ];
        yield 'multiple statements ending in expression' => [
            'code' => '$a = 5; $a * 3',
            'expectedOutput' => "=> 15\n",
        ];
        yield 'string concatenation' => [
            'code' => '"Neo" . "Tinker"',
            'expectedOutput' => "=> \"NeoTinker\"\n",
        ];
        yield 'echo statement without return value' => [
            'code' => 'echo "hello from tinker";',
            'expectedOutput' => 'hello from tinker',
        ];
        yield 'explicit return statement' => [
            'code' => '$x = [1, 2]; return count($x);',
            'expectedOutput' => "=> 2\n",
        ];
    }

    #[DataProvider('provideExecutionCases')]
    public function testNativeShellExecuteEvaluatesExpressionsAndStatements(string $code, string $expectedOutput): void
    {
        [$in, $out] = $this->createMemoryStreams();
        $shell = new NativePhpShell($in, $out);

        $exitCode = $shell->run([], $code);

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertSame($expectedOutput, $this->readStream($out));
    }

    public function testNativeShellExecuteUsesInjectedVariablesAndHandlesThrowables(): void
    {
        [$in, $out] = $this->createMemoryStreams();
        $shell = new NativePhpShell($in, $out);

        $service = new class {
            public function greet(string $name): string
            {
                return 'Hello, ' . $name;
            }
        };

        $okExit = $shell->run(['service' => $service], '$service->greet("Neo")');
        self::assertSame(ExitCode::OK, $okExit);
        self::assertSame("=> \"Hello, Neo\"\n", $this->readStream($out));

        [$errIn, $errOut] = $this->createMemoryStreams();
        $errorShell = new NativePhpShell($errIn, $errOut);

        $failExit = $errorShell->run([], 'throw new \RuntimeException("boom");');
        self::assertSame(ExitCode::FAILURE, $failExit);
        $errorText = $this->readStream($errOut);
        self::assertStringContainsString('RuntimeException', $errorText);
        self::assertStringContainsString('boom', $errorText);

        [$parseIn, $parseOut] = $this->createMemoryStreams();
        $parseShell = new NativePhpShell($parseIn, $parseOut);
        $parseExit = $parseShell->run([], '1 + ');
        self::assertSame(ExitCode::FAILURE, $parseExit);
        self::assertStringContainsString('ParseError', $this->readStream($parseOut));
    }

    public function testNativeShellInteractiveSessionSharesVariablesPreservesLastAndSupportsBuiltins(): void
    {
        $script = implode("\n", [
            '$a = 10',
            '$b = 32',
            '$a + $b',
            '$_ * 2',
            '$last + 1',
            'echo "echoed\n";',
            '$last',
            'invalid syntax (',
            'vars',
            'help',
            'quit',
        ]) . "\n";

        [$in, $out] = $this->createMemoryStreams($script);
        $shell = new NativePhpShell($in, $out);

        $exitCode = $shell->run(['appName' => 'NeoApp']);
        $output = $this->readStream($out);

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertStringContainsString('neo> ', $output);
        self::assertStringContainsString('=> 42', $output);
        self::assertStringContainsString('=> 84', $output);
        self::assertStringContainsString('=> 85', $output);
        self::assertStringContainsString("echoed\n", $output);
        self::assertStringContainsString('ParseError:', $output);
        self::assertStringContainsString('$appName = "NeoApp"', $output);
        self::assertStringContainsString('$a = 10', $output);
        self::assertStringContainsString('$b = 32', $output);
        self::assertStringContainsString('$last = 85', $output);
        self::assertStringContainsString('$_ = 85', $output);
        self::assertStringContainsString('exit, quit', $output);
    }

    public function testPsyShShellAvailabilityAndThrowsWhenNotInstalled(): void
    {
        self::assertFalse(PsyShShell::isAvailable());

        $shell = new PsyShShell();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PsySH is not installed');

        $shell->run([]);
    }

    public function testTinkerContextProvidesDefaultsWithGracefulFallbackAndExtraVariables(): void
    {
        $context = new TinkerContext(
            extraVariables: ['custom' => 'value', 'invalid-name' => 'ignored', 'this' => 'ignored'],
            projectRoot: $this->tempDir,
        );

        $variables = $context->variables();

        self::assertInstanceOf(Container::class, $variables['container']);
        self::assertInstanceOf(ConfigRepositoryInterface::class, $variables['config']);
        self::assertSame('value', $variables['custom']);
        self::assertArrayNotHasKey('invalid-name', $variables);
        self::assertArrayNotHasKey('this', $variables);

        mkdir($this->tempDir . '/Config', 0775, true);
        file_put_contents($this->tempDir . '/Config/broken.php', '<?php return "not-an-array";');

        $brokenContext = new TinkerContext(projectRoot: $this->tempDir);
        $fallbackVars = $brokenContext->variables();

        self::assertInstanceOf(ConfigRepositoryInterface::class, $fallbackVars['config']);
        self::assertSame([], $fallbackVars['config']->all());
    }

    public function testTinkerCommandExecutesWithAliasesAndCleansUpAutoloader(): void
    {
        $modelsDir = $this->tempDir . '/App/Models';
        mkdir($modelsDir, 0775, true);
        file_put_contents(
            $modelsDir . '/CommandSampleModel.php',
            "<?php\nnamespace TinkerCmdTest\\Models;\nclass CommandSampleModel { public static function label(): string { return 'sample-ok'; } }\n"
        );

        [$in, $out] = $this->createMemoryStreams();
        $aliaser = new ClassAliaser([$modelsDir => 'TinkerCmdTest\\Models\\']);
        $this->aliasers[] = $aliaser;

        $command = new TinkerCommand(
            shell: new NativePhpShell($in, $out),
            context: new TinkerContext(extraVariables: ['prefix' => 'v2'], projectRoot: $this->tempDir),
            aliaser: $aliaser,
        );

        $beforeCount = count(spl_autoload_functions());
        $app = new Application('neof', '2.0', static fn (int $code = 0): int => $code);
        $app->add($command);

        $exitCode = $app->handle(['neof', 'tinker', '-e', '$prefix . ":" . CommandSampleModel::label()']);

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertSame("=> \"v2:sample-ok\"\n", $this->readStream($out));
        self::assertSame($beforeCount, count(spl_autoload_functions()));
    }

    public function testTinkerCommandRespectsNoAliasAndNativeOptions(): void
    {
        $modelsDir = $this->tempDir . '/App/Models';
        mkdir($modelsDir, 0775, true);
        file_put_contents(
            $modelsDir . '/DisabledAliasModel.php',
            "<?php\nnamespace TinkerNoAliasTest\\Models;\nclass DisabledAliasModel {}\n"
        );

        [$in, $out] = $this->createMemoryStreams();
        $aliaser = new ClassAliaser([$modelsDir => 'TinkerNoAliasTest\\Models\\']);
        $this->aliasers[] = $aliaser;

        $command = new TinkerCommand(
            shell: new NativePhpShell($in, $out),
            context: new TinkerContext(projectRoot: $this->tempDir),
            aliaser: $aliaser,
        );

        $beforeCount = count(spl_autoload_functions());
        $app = new Application('neof', '2.0', static fn (int $code = 0): int => $code);
        $app->add($command);

        $exitCode = $app->handle(['neof', 'tinker', '--no-alias', '--native', '-e', 'class_exists("DisabledAliasModel")']);

        self::assertSame(ExitCode::OK, $exitCode);
        self::assertSame("=> false\n", $this->readStream($out));
        self::assertSame($beforeCount, count(spl_autoload_functions()));
        self::assertFalse(class_exists('DisabledAliasModel'));
    }

    public function testTinkerCommandDelegatesFlagsToInjectedShell(): void
    {
        $captured = ['variables' => [], 'execute' => null, 'calls' => 0];
        $spyShell = new class ($captured) implements ShellInterface {
            /** @param array{variables:array<string,mixed>,execute:?string,calls:int} $captured */
            public function __construct(private array &$captured)
            {
            }

            public function run(array $variables, ?string $execute = null): int
            {
                $this->captured['variables'] = $variables;
                $this->captured['execute'] = $execute;
                $this->captured['calls']++;

                return ExitCode::OK;
            }
        };

        $aliaser = new ClassAliaser([]);
        $this->aliasers[] = $aliaser;

        $command = new TinkerCommand(
            shell: $spyShell,
            context: new TinkerContext(extraVariables: ['marker' => 123], projectRoot: $this->tempDir),
            aliaser: $aliaser,
        );

        $command->parse(['neof', '--execute', 'echo 1;', '--native']);
        $status = $command->execute();

        self::assertSame(ExitCode::OK, $status);
        self::assertSame(1, $captured['calls']);
        self::assertSame('echo 1;', $captured['execute']);
        self::assertSame(123, $captured['variables']['marker']);
    }

    public function testNativeShellFormatsComplexValuesAndExitsCleanlyOnEof(): void
    {
        [$in, $out] = $this->createMemoryStreams();
        $shell = new NativePhpShell($in, $out);

        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'ok';
            }
        };

        $payload = [
            'closure' => static fn (): int => 1,
            'stringable' => $stringable,
            'nested' => [[[[['deep']]]]],
            'flag' => true,
        ];

        $exitCode = $shell->run(['payload' => $payload], '$payload');

        self::assertSame(ExitCode::OK, $exitCode);
        $formatted = $this->readStream($out);
        self::assertStringContainsString('"closure" => Closure', $formatted);
        self::assertStringContainsString('"stringable" =>', $formatted);
        self::assertStringContainsString('"flag" => true', $formatted);
        self::assertStringContainsString('[...]', $formatted);

        [$eofIn, $eofOut] = $this->createMemoryStreams('');
        $eofShell = new NativePhpShell($eofIn, $eofOut);
        self::assertSame(ExitCode::OK, $eofShell->run([]));
        self::assertSame("neo> \n", $this->readStream($eofOut));
    }

    public function testTinkerContextWorksWithDefaultProjectRoot(): void
    {
        ProjectRoot::set($this->tempDir);
        $context = new TinkerContext();
        $variables = $context->variables();

        self::assertInstanceOf(Container::class, $variables['container']);
        self::assertInstanceOf(ConfigRepositoryInterface::class, $variables['config']);
    }

    /**
     * @return array{0:resource,1:resource}
     */
    private function createMemoryStreams(string $initialInput = ''): array
    {
        $in = fopen('php://memory', 'r+b');
        $out = fopen('php://memory', 'r+b');

        self::assertIsResource($in);
        self::assertIsResource($out);

        if ($initialInput !== '') {
            fwrite($in, $initialInput);
            rewind($in);
        }

        return [$in, $out];
    }

    /**
     * @param resource $stream
     */
    private function readStream(mixed $stream): string
    {
        rewind($stream);
        $content = stream_get_contents($stream);

        return is_string($content) ? $content : '';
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
