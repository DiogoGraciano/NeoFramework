<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Migrations\Introspection;

use Diogodg\Neoorm\Schema\Type\TypeName;
use Diogodg\Neoorm\Schema\Type\TypeSpec;
use Diogodg\Neoorm\Schema\Value\DefaultValue;

/**
 * Traduz o que o catálogo do SQLite (`PRAGMA table_info`) devolve para o IR.
 */
final class SqliteNormalizer
{
    private function __construct()
    {
    }

    public static function type(string $declared): TypeSpec
    {
        $normalized = trim($declared);
        if ($normalized === '') {
            return TypeSpec::parse('TEXT');
        }

        return TypeSpec::parse($normalized);
    }

    public static function default(?string $raw, TypeSpec $type): DefaultValue
    {
        if ($raw === null) {
            return DefaultValue::none();
        }

        $value = trim($raw);

        if (strcasecmp($value, 'NULL') === 0) {
            return DefaultValue::null();
        }

        if (preg_match('/^(CURRENT_TIMESTAMP|CURRENT_DATE|CURRENT_TIME)$/i', $value) === 1) {
            return DefaultValue::expression(strtoupper($value));
        }

        $quoted = preg_match("/^'(.*)'$/s", $value, $matches) === 1;
        if ($quoted) {
            $unquoted = str_replace("''", "'", $matches[1]);

            return DefaultValue::literal($unquoted);
        }

        if ($type->name === TypeName::Boolean) {
            $lowered = strtolower($value);
            if ($lowered === '1' || $lowered === 'true') {
                return DefaultValue::literal(true);
            }
            if ($lowered === '0' || $lowered === 'false') {
                return DefaultValue::literal(false);
            }
        }

        if ($type->name->isIntegral() && preg_match('/^-?\d+$/', $value) === 1) {
            return DefaultValue::literal((int) $value);
        }

        if ($type->isNumeric() && is_numeric($value)) {
            return DefaultValue::literal((float) $value);
        }

        return DefaultValue::expression($value);
    }
}
