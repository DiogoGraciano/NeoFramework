<?php
declare(strict_types=1);

namespace NeoFramework\Tinker;

use BackedEnum;
use Closure;
use CompileError;
use InvalidArgumentException;
use NeoFramework\Core\Commands\ExitCode;
use PhpToken;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Pure PHP REPL shell operating on configurable input and output streams.
 */
final class NativePhpShell implements ShellInterface
{
    private const string PROMPT = 'neo> ';

    /** @var resource */
    private mixed $input;

    /** @var resource */
    private mixed $output;

    /** @var resource */
    private mixed $errorOutput;

    /**
     * @param resource|null $input
     * @param resource|null $output
     * @param resource|null $errorOutput
     */
    public function __construct(
        mixed $input = null,
        mixed $output = null,
        mixed $errorOutput = null,
    ) {
        $this->input = $this->resolveStream($input, defined('STDIN') ? STDIN : null, 'input');
        $this->output = $this->resolveStream($output, defined('STDOUT') ? STDOUT : null, 'output');
        $this->errorOutput = $this->resolveStream(
            $errorOutput,
            $output !== null ? $this->output : (defined('STDERR') ? STDERR : null),
            'errorOutput',
        );
    }

    /**
     * @param array<string,mixed> $variables
     */
    public function run(array $variables, ?string $execute = null): int
    {
        $scope = $this->normalizeScope($variables);

        if ($execute !== null) {
            return $this->executeSnippet($execute, $scope);
        }

        return $this->runInteractive($scope);
    }

    /**
     * @param array<string,mixed> $scope
     */
    private function executeSnippet(string $code, array &$scope): int
    {
        $trimmed = trim($code);
        if ($trimmed === '') {
            return ExitCode::OK;
        }

        $command = strtolower(rtrim($trimmed, "; \t\r\n"));
        if ($command === 'exit' || $command === 'quit') {
            return ExitCode::OK;
        }

        try {
            [, $result] = $this->evaluateCode($trimmed, $scope);
        } catch (Throwable $e) {
            $this->write($this->errorOutput, $e::class . ': ' . $e->getMessage() . PHP_EOL);

            return ExitCode::FAILURE;
        }

        if ($result !== null) {
            $this->write($this->output, '=> ' . $this->formatValue($result) . PHP_EOL);
        }

        return ExitCode::OK;
    }

    /**
     * @param array<string,mixed> $scope
     */
    private function runInteractive(array &$scope): int
    {
        while (true) {
            $this->write($this->output, self::PROMPT);

            $line = fgets($this->input);
            if ($line === false) {
                $this->write($this->output, PHP_EOL);

                return ExitCode::OK;
            }

            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $command = strtolower(rtrim($trimmed, "; \t\r\n"));
            if ($command === 'exit' || $command === 'quit') {
                return ExitCode::OK;
            }

            if ($command === 'help' || $command === '?') {
                $this->writeHelp();

                continue;
            }

            if ($command === 'vars') {
                $this->writeVars($scope);

                continue;
            }

            try {
                [$isExpression, $result] = $this->evaluateCode($trimmed, $scope);
            } catch (Throwable $e) {
                $this->write($this->errorOutput, $e::class . ': ' . $e->getMessage() . PHP_EOL);

                continue;
            }

            if ($isExpression || $result !== null) {
                $scope['last'] = $result;
                $scope['_'] = $result;
            }

            if ($result !== null) {
                $this->write($this->output, '=> ' . $this->formatValue($result) . PHP_EOL);
            }
        }
    }

    /**
     * @param array<string,mixed> $scope
     *
     * @return array{0:bool,1:mixed}
     */
    private function evaluateCode(string $code, array &$scope): array
    {
        $prepared = $this->prepareCode($code);
        if ($prepared['code'] === '') {
            return [false, null];
        }

        $obLevel = ob_get_level();
        ob_start();

        try {
            $result = self::evaluateWithScope($prepared['code'], $scope);
        } finally {
            $captured = '';
            while (ob_get_level() > $obLevel) {
                $chunk = ob_get_clean();
                if (is_string($chunk)) {
                    $captured = $chunk . $captured;
                }
            }

            if ($captured !== '') {
                $this->write($this->output, $captured);
            }
        }

        return [$prepared['isExpression'], $result];
    }

    /**
     * Evaluate code inside an isolated frame so internal variables do not leak into scope.
     *
     * @param array<string,mixed> $__tinkerScope
     */
    private static function evaluateWithScope(string $__tinkerCode, array &$__tinkerScope): mixed
    {
        extract($__tinkerScope, EXTR_SKIP);

        try {
            return eval($__tinkerCode);
        } finally {
            $__tinkerDefined = get_defined_vars();
            unset(
                $__tinkerDefined['__tinkerCode'],
                $__tinkerDefined['__tinkerScope'],
                $__tinkerDefined['__tinkerDefined'],
            );
            $__tinkerScope = $__tinkerDefined;
        }
    }

    /**
     * @return array{code:string,isExpression:bool}
     */
    private function prepareCode(string $code): array
    {
        $trimmed = trim($code);
        if ($trimmed === '' || !$this->hasExecutableTokens($trimmed)) {
            return ['code' => '', 'isExpression' => false];
        }

        [$prefix, $tail] = $this->splitTrailingStatement($trimmed);
        $tailExpr = $this->stripTrailingSemicolons($tail);

        if ($tailExpr !== '' && $this->hasExecutableTokens($tailExpr) && $this->isSingleExpression($tailExpr)) {
            $wrapped = ($prefix !== '' ? $prefix . "\n" : '') . "return (\n" . $tailExpr . "\n);";

            return ['code' => $wrapped, 'isExpression' => true];
        }

        $normalized = str_ends_with($trimmed, ';') || str_ends_with($trimmed, '}') ? $trimmed : $trimmed . ';';

        return ['code' => $normalized, 'isExpression' => false];
    }

    private function hasExecutableTokens(string $code): bool
    {
        foreach (PhpToken::tokenize('<?php ' . $code) as $token) {
            if (!$token->isIgnorable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split preceding top-level statements from the final statement or expression.
     *
     * @return array{0:string,1:string}
     */
    private function splitTrailingStatement(string $code): array
    {
        $tokens = PhpToken::tokenize('<?php ' . $code);
        $depth = 0;
        $lastSplitSemicolonEnd = null;
        $sawMeaningfulAfterSemicolon = false;
        $pendingSplitEnd = null;

        foreach ($tokens as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            if ($pendingSplitEnd !== null) {
                $lastSplitSemicolonEnd = $pendingSplitEnd;
                $pendingSplitEnd = null;
                $sawMeaningfulAfterSemicolon = true;
            }

            $text = $token->text;
            if ($text === '(' || $text === '[' || $text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth = max(0, $depth - 1);
            } elseif ($text === ';' && $depth === 0) {
                $offset = $token->pos - 6;
                if ($offset >= 0) {
                    $pendingSplitEnd = $offset + 1;
                    $sawMeaningfulAfterSemicolon = false;
                }
            }
        }

        if ($lastSplitSemicolonEnd === null || !$sawMeaningfulAfterSemicolon) {
            return ['', $code];
        }

        return [
            substr($code, 0, $lastSplitSemicolonEnd),
            substr($code, $lastSplitSemicolonEnd),
        ];
    }

    private function stripTrailingSemicolons(string $code): string
    {
        $tokens = PhpToken::tokenize('<?php ' . $code);
        $lastMeaningful = null;

        foreach ($tokens as $index => $token) {
            if (!$token->isIgnorable()) {
                $lastMeaningful = $index;
            }
        }

        if ($lastMeaningful !== null && $tokens[$lastMeaningful]->text === ';') {
            $offset = $tokens[$lastMeaningful]->pos - 6;
            if ($offset >= 0) {
                $before = substr($code, 0, $offset);
                $after = substr($code, $offset + 1);

                return $this->stripTrailingSemicolons($before . $after);
            }
        }

        return trim($code);
    }

    private function isSingleExpression(string $expression): bool
    {
        try {
            eval("return; return (\n" . $expression . "\n);");

            return true;
        } catch (CompileError) {
            return false;
        }
    }

    /**
     * @param array<string,mixed> $variables
     *
     * @return array<string,mixed>
     */
    private function normalizeScope(array $variables): array
    {
        $scope = [];

        foreach ($variables as $name => $value) {
            if (
                is_string($name)
                && $name !== 'this'
                && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $name) === 1
            ) {
                $scope[$name] = $value;
            }
        }

        if (!array_key_exists('last', $scope)) {
            $scope['last'] = null;
        }

        if (!array_key_exists('_', $scope)) {
            $scope['_'] = null;
        }

        return $scope;
    }

    private function writeHelp(): void
    {
        $help = implode(PHP_EOL, [
            'NeoFramework Tinker REPL commands:',
            '  help, ?       Show this help message',
            '  vars          List variables currently in scope',
            '  exit, quit    Exit the REPL session',
            'Tips: $last and $_ hold the last evaluated value.',
        ]) . PHP_EOL;

        $this->write($this->output, $help);
    }

    /**
     * @param array<string,mixed> $scope
     */
    private function writeVars(array $scope): void
    {
        $sorted = $scope;
        ksort($sorted, SORT_STRING);

        if ($sorted === []) {
            $this->write($this->output, '(no variables in scope)' . PHP_EOL);

            return;
        }

        foreach ($sorted as $name => $value) {
            $formatted = $this->formatValue($value);
            if (strlen($formatted) > 120) {
                $formatted = substr($formatted, 0, 117) . '...';
            }

            $this->write($this->output, '  $' . $name . ' = ' . $formatted . PHP_EOL);
        }
    }

    private function formatValue(mixed $value, int $depth = 0): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : var_export($value, true);
        }

        if (is_resource($value)) {
            return sprintf('resource(%s)', get_resource_type($value));
        }

        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }

            if ($depth >= 4) {
                return '[...]';
            }

            $parts = [];
            $isList = array_is_list($value);

            foreach ($value as $key => $item) {
                $formattedItem = $this->formatValue($item, $depth + 1);
                $parts[] = $isList
                    ? $formattedItem
                    : $this->formatValue($key, $depth + 1) . ' => ' . $formattedItem;
            }

            return '[' . implode(', ', $parts) . ']';
        }

        if ($value instanceof BackedEnum) {
            return sprintf('%s::%s (%s)', $value::class, $value->name, $this->formatValue($value->value, $depth + 1));
        }

        if ($value instanceof UnitEnum) {
            return $value::class . '::' . $value->name;
        }

        if (is_object($value)) {
            if ($value instanceof Closure) {
                return 'Closure';
            }

            if ($value instanceof Stringable) {
                return $value::class . ' ' . $this->formatValue((string) $value, $depth + 1);
            }

            return $value::class . ' #' . spl_object_id($value);
        }

        return get_debug_type($value);
    }

    /**
     * @param resource $stream
     */
    private function write(mixed $stream, string $content): void
    {
        fwrite($stream, $content);
    }

    /**
     * @return resource
     */
    private function resolveStream(mixed $stream, mixed $default, string $name): mixed
    {
        if ($stream === null) {
            if (!is_resource($default)) {
                throw new InvalidArgumentException("Default stream for {$name} is not available.");
            }

            return $default;
        }

        if (!is_resource($stream)) {
            throw new InvalidArgumentException("Stream {$name} must be a valid resource.");
        }

        return $stream;
    }
}
