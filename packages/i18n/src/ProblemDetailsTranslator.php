<?php
declare(strict_types=1);

namespace NeoFramework\I18n;

/** Translates RFC 9457 Problem Details payloads (`title`, `detail`, and nested `errors`). */
final readonly class ProblemDetailsTranslator
{
    public function __construct(
        private TranslatorInterface $translator,
        private string $keyPrefix = '',
    ) {
    }

    /**
     * @param array<string, mixed> $problem
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>
     */
    public function translate(array $problem, array $params = [], ?string $locale = null): array
    {
        if (isset($problem['title']) && is_string($problem['title'])) {
            $problem['title'] = $this->translateText($problem['title'], $params, $locale);
        }

        if (isset($problem['detail']) && is_string($problem['detail'])) {
            $problem['detail'] = $this->translateText($problem['detail'], $params, $locale);
        }

        if (isset($problem['errors']) && is_array($problem['errors'])) {
            $problem['errors'] = $this->translateErrors($problem['errors'], $params, $locale);
        }

        return $problem;
    }

    /**
     * @param array<int|string, mixed> $errors
     * @param array<int|string, mixed> $baseParams
     * @return array<int|string, mixed>
     */
    private function translateErrors(
        array $errors,
        array $baseParams,
        ?string $locale,
        ?string $field = null,
    ): array {
        $entryParams = $this->mergeFieldParam($baseParams, $field);
        if (isset($errors['params']) && is_array($errors['params'])) {
            $entryParams = [...$entryParams, ...$errors['params']];
        }

        $translated = [];

        foreach ($errors as $key => $value) {
            if ($key === 'params') {
                $translated[$key] = $value;

                continue;
            }

            $childField = is_string($key) && !in_array($key, ['message', 'detail', 'title', 'field', 'pointer', 'code'], true)
                ? $key
                : $field;

            if (is_string($value)) {
                if (in_array($key, ['field', 'pointer', 'code'], true)) {
                    $translated[$key] = $value;

                    continue;
                }

                $itemParams = is_string($key) && !in_array($key, ['message', 'detail', 'title'], true)
                    ? $this->mergeFieldParam($entryParams, $key)
                    : $entryParams;

                $translated[$key] = $this->translateText($value, $itemParams, $locale);

                continue;
            }

            if (is_array($value)) {
                $translated[$key] = $this->translateErrors($value, $baseParams, $locale, $childField);

                continue;
            }

            $translated[$key] = $value;
        }

        return $translated;
    }

    /** @param array<int|string, mixed> $params */
    private function translateText(string $text, array $params, ?string $locale): string
    {
        if ($this->keyPrefix !== '') {
            $prefixed = $this->keyPrefix . $text;
            if ($this->translator->has($prefixed, $locale)) {
                return $this->translator->trans($prefixed, $params, $locale);
            }
        }

        if ($this->translator->has($text, $locale)) {
            return $this->translator->trans($text, $params, $locale);
        }

        return $text;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int|string, mixed>
     */
    private function mergeFieldParam(array $params, ?string $field): array
    {
        if ($field === null || array_key_exists('field', $params)) {
            return $params;
        }

        return [...$params, 'field' => $field];
    }
}
