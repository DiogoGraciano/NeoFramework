<?php
declare(strict_types=1);

namespace NeoFramework\Serializer;

use JsonException;
use NeoFramework\Core\Response;
use NeoFramework\Serializer\Exceptions\SerializerException;

/**
 * Serializa objetos, recursos e coleções paginadas para arrays normalizados, JSON ou Response PSR-7.
 */
final readonly class Serializer
{
    private Normalizer $normalizer;

    public function __construct(?Normalizer $normalizer = null)
    {
        $this->normalizer = $normalizer ?? new Normalizer();
    }

    public function normalize(mixed $data, ?SerializationContext $context = null): mixed
    {
        return $this->normalizer->normalize($data, $context);
    }

    public function toJson(
        mixed $data,
        ?SerializationContext $context = null,
        int $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ): string {
        $normalized = $this->normalize($data, $context);

        try {
            return json_encode($normalized, $flags | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new SerializerException('Failed to encode value to JSON: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function toResponse(mixed $data, int $status = 200, ?SerializationContext $context = null): Response
    {
        return new Response(
            status: $status,
            headers: ['Content-Type' => 'application/json; charset=UTF-8'],
            body: $this->toJson($data, $context),
        );
    }
}
