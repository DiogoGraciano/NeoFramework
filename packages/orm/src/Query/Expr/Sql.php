<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Query\Expr;

/**
 * Um fragmento de SQL escrito à mão. A via de escape, declarada como tal.
 *
 * **O fragmento não é sanitizado.** Nunca o monte a partir de entrada do usuário.
 *
 * A diferença para o `Raw` que isto substitui é que aqui o fragmento aceita binds:
 *
 * ```php
 * sql('EXTRACT(YEAR FROM ?) = ?', $u->created_at, 2026)
 * ```
 *
 * O `Raw` antigo não tinha como parametrizar nada, então quem precisava de uma
 * expressão com valor tinha só duas saídas: interpolar o valor no fragmento — que é
 * a injeção que a 2.0 veio fechar — ou desistir da expressão. Aceitar binds é o que
 * torna a via de escape utilizável sem ser perigosa: o texto é responsabilidade de
 * quem escreve, os valores continuam sendo parâmetros.
 *
 * O marcador é `?`, posicional, substituído em ordem pelos placeholders nomeados que
 * o compilador aloca. Um `?` a mais ou a menos que os binds informados é erro na
 * construção, não no banco.
 */
final readonly class Sql implements Expression
{
    /** @var list<Expression> */
    public array $binds;

    public function __construct(public string $fragment, mixed ...$binds)
    {
        $this->binds = Value::wrapAll($binds);

        $markers = count(self::placeholderOffsets($fragment));

        if ($markers !== count($this->binds)) {
            throw new \InvalidArgumentException(
                "O fragmento tem {$markers} marcador(es) '?' e recebeu " . count($this->binds)
                . " bind(s): {$fragment}. Contar isto aqui troca um erro de sintaxe do banco, "
                . 'sem contexto, por um erro que aponta o fragmento.',
            );
        }
    }

    /**
     * Localiza os offsets dos marcadores `?` fora de literais SQL entre aspas simples
     * e ignorando operadores JSONB do PostgreSQL (`?|`, `?&`).
     *
     * @return list<int>
     */
    public static function placeholderOffsets(string $fragment): array
    {
        $offsets = [];
        $length = strlen($fragment);
        $inSingleQuote = false;

        for ($i = 0; $i < $length; $i++) {
            $ch = $fragment[$i];

            if ($inSingleQuote) {
                if ($ch === "'") {
                    if ($i + 1 < $length && $fragment[$i + 1] === "'") {
                        $i++;
                    } else {
                        $inSingleQuote = false;
                    }
                }
                continue;
            }

            if ($ch === "'") {
                $inSingleQuote = true;
                continue;
            }

            if ($ch === '?') {
                $next = $i + 1 < $length ? $fragment[$i + 1] : '';
                if ($next === '|' || $next === '&') {
                    $i++;
                    continue;
                }
                $offsets[] = $i;
            }
        }

        return $offsets;
    }
}
