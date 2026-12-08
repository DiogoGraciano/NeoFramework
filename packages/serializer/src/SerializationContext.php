<?php
declare(strict_types=1);

namespace NeoFramework\Serializer;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Contexto imutável que controla grupos, profundidade, formato de data, redação e ciclos.
 */
final readonly class SerializationContext
{
    /** @var list<string> */
    public array $groups;

    /**
     * @param list<string>|string $groups
     * @param 'null'|'throw' $circularReferencePolicy
     */
    public function __construct(
        array|string $groups = [],
        public int $maxDepth = 16,
        public string $dateFormat = DateTimeInterface::ATOM,
        public bool $redactSensitive = true,
        public string $sensitiveReplacement = '[REDACTED]',
        public string $circularReferencePolicy = 'null',
        public bool $skipNulls = false,
        public int $depth = 0,
    ) {
        if ($maxDepth < 0) {
            throw new InvalidArgumentException('maxDepth must be zero or positive.');
        }

        if ($depth < 0) {
            throw new InvalidArgumentException('depth must be zero or positive.');
        }

        if ($dateFormat === '') {
            throw new InvalidArgumentException('dateFormat cannot be empty.');
        }

        if (!in_array($circularReferencePolicy, ['null', 'throw'], true)) {
            throw new InvalidArgumentException("Invalid circularReferencePolicy: '{$circularReferencePolicy}'. Expected 'null' or 'throw'.");
        }

        $this->groups = self::normalizeGroups($groups);
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * @param string|array<array-key, string> ...$groups
     */
    public function withGroups(string|array ...$groups): self
    {
        $normalized = [];
        foreach ($groups as $group) {
            if (is_array($group)) {
                foreach ($group as $item) {
                    $normalized[] = $item;
                }
            } else {
                $normalized[] = $group;
            }
        }

        return $this->cloneWith(groups: self::normalizeGroups($normalized));
    }

    public function withDepth(int $depth): self
    {
        return $this->cloneWith(depth: $depth);
    }

    public function withMaxDepth(int $maxDepth): self
    {
        return $this->cloneWith(maxDepth: $maxDepth);
    }

    public function withDateFormat(string $dateFormat): self
    {
        return $this->cloneWith(dateFormat: $dateFormat);
    }

    public function withRedactSensitive(bool $redactSensitive = true, ?string $sensitiveReplacement = null): self
    {
        return $this->cloneWith(
            redactSensitive: $redactSensitive,
            sensitiveReplacement: $sensitiveReplacement ?? $this->sensitiveReplacement,
        );
    }

    public function withSensitiveReplacement(string $sensitiveReplacement): self
    {
        return $this->cloneWith(sensitiveReplacement: $sensitiveReplacement);
    }

    /**
     * @param 'null'|'throw' $circularReferencePolicy
     */
    public function withCircularReferencePolicy(string $circularReferencePolicy): self
    {
        return $this->cloneWith(circularReferencePolicy: $circularReferencePolicy);
    }

    public function withSkipNulls(bool $skipNulls = true): self
    {
        return $this->cloneWith(skipNulls: $skipNulls);
    }

    public function hasGroup(string $group): bool
    {
        return in_array($group, $this->groups, true);
    }

    /**
     * @param list<string> $memberGroups
     */
    public function allowsGroups(array $memberGroups): bool
    {
        return $this->groups === [] || array_intersect($this->groups, $memberGroups) !== [];
    }

    /**
     * @param list<string>|null $groups
     * @param 'null'|'throw'|null $circularReferencePolicy
     */
    private function cloneWith(
        ?array $groups = null,
        ?int $maxDepth = null,
        ?string $dateFormat = null,
        ?bool $redactSensitive = null,
        ?string $sensitiveReplacement = null,
        ?string $circularReferencePolicy = null,
        ?bool $skipNulls = null,
        ?int $depth = null,
    ): self {
        return new self(
            groups: $groups ?? $this->groups,
            maxDepth: $maxDepth ?? $this->maxDepth,
            dateFormat: $dateFormat ?? $this->dateFormat,
            redactSensitive: $redactSensitive ?? $this->redactSensitive,
            sensitiveReplacement: $sensitiveReplacement ?? $this->sensitiveReplacement,
            circularReferencePolicy: $circularReferencePolicy ?? $this->circularReferencePolicy,
            skipNulls: $skipNulls ?? $this->skipNulls,
            depth: $depth ?? $this->depth,
        );
    }

    /**
     * @param array<array-key, string>|string $groups
     *
     * @return list<string>
     */
    private static function normalizeGroups(array|string $groups): array
    {
        $list = is_array($groups) ? array_values($groups) : [$groups];

        return array_values(array_unique(array_filter(
            $list,
            static fn (string $group): bool => $group !== '',
        )));
    }
}
