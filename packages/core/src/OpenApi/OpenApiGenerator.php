<?php
declare(strict_types=1);

namespace NeoFramework\Core\OpenApi;

use NeoFramework\Core\Attributes\Authenticated;
use NeoFramework\Core\Attributes\Authorize;
use NeoFramework\Core\Attributes\CurrentUser;
use NeoFramework\Core\Attributes\OpenApiExclude;
use NeoFramework\Core\Attributes\OpenApiOperation;
use NeoFramework\Core\Attributes\OpenApiResponse;
use NeoFramework\Core\Attributes\OpenApiTag;
use NeoFramework\Core\Http\DtoBinder;
use NeoFramework\Core\Http\DtoMetadata;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\RouteCollection;
use NeoFramework\Core\Routing\RouteDefinition;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Generates an OpenAPI 3.1.0 specification directly from NeoFramework routes,
 * controller attributes, and compiled DTO metadata.
 */
final class OpenApiGenerator
{
    private const BODY_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * @param string|null $pathPrefix Optional path prefix filter (e.g. '/api')
     *
     * @return array<string, mixed>
     */
    public function generate(
        RouteCollection $routes,
        ?OpenApiInfo $info = null,
        ?string $pathPrefix = null,
    ): array {
        $info ??= new OpenApiInfo();
        $schemas = new OpenApiSchemaBuilder();
        $paths = [];
        $securitySchemes = [];
        $tagsIndex = [];

        foreach ($routes->all() as $route) {
            if ($pathPrefix !== null && $pathPrefix !== '' && !str_starts_with($route->path, $pathPrefix)) {
                continue;
            }
            if (!class_exists($route->controller) || !method_exists($route->controller, $route->action)) {
                continue;
            }

            $classRef = new \ReflectionClass($route->controller);
            $methodRef = $classRef->getMethod($route->action);

            if ($classRef->getAttributes(OpenApiExclude::class) !== [] || $methodRef->getAttributes(OpenApiExclude::class) !== []) {
                continue;
            }

            [$openApiPath, $pathPlaceholders] = self::normalizePath($route->path);

            $methods = array_values(array_diff(
                array_map(strtoupper(...), $route->methods),
                ['HEAD', 'OPTIONS'],
            ));

            foreach ($methods as $method) {
                $operation = $this->buildOperation(
                    $route,
                    $method,
                    $classRef,
                    $methodRef,
                    $pathPlaceholders,
                    $schemas,
                    $securitySchemes,
                    $tagsIndex,
                );

                $paths[$openApiPath][strtolower($method)] = $operation;
            }
        }

        ksort($paths);

        $infoBlock = [
            'title' => $info->title,
            'version' => $info->version,
        ];
        if ($info->description !== null && $info->description !== '') {
            $infoBlock['description'] = $info->description;
        }

        $document = [
            'openapi' => '3.1.0',
            'info' => $infoBlock,
        ];

        if ($info->servers !== []) {
            $document['servers'] = $info->servers;
        }

        if ($tagsIndex !== []) {
            ksort($tagsIndex);
            $document['tags'] = array_values($tagsIndex);
        }

        $document['paths'] = $paths;

        $components = [];
        if ($schemas->components() !== []) {
            $components['schemas'] = $schemas->components();
        }
        if ($securitySchemes !== []) {
            ksort($securitySchemes);
            $components['securitySchemes'] = $securitySchemes;
        }
        if ($components !== []) {
            $document['components'] = $components;
        }

        return $document;
    }

    public function toJson(
        RouteCollection $routes,
        ?OpenApiInfo $info = null,
        ?string $pathPrefix = null,
        bool $pretty = true,
    ): string {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($this->generate($routes, $info, $pathPrefix), $flags);
    }

    /**
     * @param \ReflectionClass<object> $classRef
     * @param array<string, array{optional:bool, pattern:?string}> $pathPlaceholders
     * @param array<string, array<string, mixed>> $securitySchemes
     * @param array<string, array{name:string, description?:string}> $tagsIndex
     *
     * @return array<string, mixed>
     */
    private function buildOperation(
        RouteDefinition $route,
        string $method,
        \ReflectionClass $classRef,
        \ReflectionMethod $methodRef,
        array $pathPlaceholders,
        OpenApiSchemaBuilder $schemas,
        array &$securitySchemes,
        array &$tagsIndex,
    ): array {
        $opAttrInstance = ($methodRef->getAttributes(OpenApiOperation::class)[0] ?? null)?->newInstance();
        $opAttr = $opAttrInstance instanceof OpenApiOperation ? $opAttrInstance : null;
        $tags = $this->resolveTags($classRef, $methodRef, $opAttr, $tagsIndex);

        $operationId = ($opAttr !== null && $opAttr->operationId !== null)
            ? $opAttr->operationId
            : ($route->name !== null && $route->name !== '' ? $route->name : self::defaultOperationId($classRef->getShortName(), $route->action, $method));

        $operation = [
            'operationId' => $operationId,
            'tags' => $tags,
        ];

        if ($opAttr?->summary !== null) {
            $operation['summary'] = $opAttr->summary;
        }
        if ($opAttr?->description !== null) {
            $operation['description'] = $opAttr->description;
        }
        if ($opAttr?->deprecated === true) {
            $operation['deprecated'] = true;
        }

        // Parameters and RequestBody
        $parametersByKey = [];
        $requestBody = null;
        $hasDto = false;

        foreach ($pathPlaceholders as $varName => $meta) {
            $schema = ['type' => 'string'];
            if ($meta['pattern'] !== null) {
                $schema['pattern'] = $meta['pattern'];
            }
            $parametersByKey['path:' . $varName] = [
                'name' => $varName,
                'in' => 'path',
                'required' => true,
                'schema' => $schema,
            ];
        }

        foreach ($methodRef->getParameters() as $param) {
            if ($param->getAttributes(CurrentUser::class) !== []) {
                continue;
            }
            $type = $param->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;

            if ($typeName !== null && in_array($typeName, [ServerRequestInterface::class, Request::class, Response::class], true)) {
                continue;
            }

            // Route placeholder parameter typed directly on the action method
            if (isset($pathPlaceholders[$param->getName()])) {
                $paramSchema = $schemas->schemaForType($typeName, false);
                if ($pathPlaceholders[$param->getName()]['pattern'] !== null && ($paramSchema['type'] ?? null) === 'string') {
                    $paramSchema['pattern'] = $pathPlaceholders[$param->getName()]['pattern'];
                }
                $parametersByKey['path:' . $param->getName()]['schema'] = $paramSchema;
                continue;
            }

            if ($typeName !== null && class_exists($typeName) && DtoBinder::supports($typeName)) {
                $hasDto = true;
                $dtoParams = DtoMetadata::of($typeName);
                $bodyParams = [];
                $usesMethodBody = in_array($method, self::BODY_METHODS, true);

                foreach ($dtoParams as $dtoParam) {
                    $source = $dtoParam->source ?? ($usesMethodBody ? 'body' : 'query');
                    $key = $dtoParam->sourceKey ?? $dtoParam->name;

                    if ($source === 'body') {
                        $bodyParams[] = $dtoParam;
                        continue;
                    }

                    $in = match ($source) {
                        'route' => 'path',
                        'header' => 'header',
                        default => 'query',
                    };

                    $entry = [
                        'name' => $key,
                        'in' => $in,
                        'required' => $in === 'path' || (!$dtoParam->hasDefault && !$dtoParam->allowsNull),
                        'schema' => $schemas->schemaForParameter($dtoParam),
                    ];
                    $parametersByKey[$in . ':' . $key] = $entry;
                }

                if ($bodyParams !== []) {
                    // Use a clean $ref when every DTO property comes from the body; inline object otherwise.
                    $bodySchema = count($bodyParams) === count($dtoParams)
                        ? $schemas->refForClass($typeName)
                        : $schemas->dtoObjectSchema($bodyParams);

                    $requestBody = [
                        'required' => !$param->allowsNull() && !$param->isDefaultValueAvailable(),
                        'content' => [
                            'application/json' => [
                                'schema' => $bodySchema,
                            ],
                        ],
                    ];
                }
            }
        }

        if ($parametersByKey !== []) {
            $operation['parameters'] = array_values($parametersByKey);
        }
        if ($requestBody !== null) {
            $operation['requestBody'] = $requestBody;
        }

        // Security from #[Authenticated]
        $authAttr = ($methodRef->getAttributes(Authenticated::class)[0] ?? $classRef->getAttributes(Authenticated::class)[0] ?? null)?->newInstance();
        $hasAuthorize = $methodRef->getAttributes(Authorize::class) !== [] || $classRef->getAttributes(Authorize::class) !== [];

        if ($authAttr instanceof Authenticated) {
            $schemeName = self::registerSecurityScheme($authAttr->guard, $securitySchemes);
            $operation['security'] = [[$schemeName => $authAttr->scopes]];
        }

        // Responses
        /** @var array<string, array<string, mixed>> $responses */
        $responses = [];
        foreach ($methodRef->getAttributes(OpenApiResponse::class) as $attr) {
            /** @var OpenApiResponse $resp */
            $resp = $attr->newInstance();
            $entry = ['description' => $resp->description];
            if ($resp->schema !== null && (class_exists($resp->schema) || enum_exists($resp->schema))) {
                $ref = $schemas->refForClass($resp->schema);
                $entry['content'] = [
                    $resp->contentType => [
                        'schema' => $resp->isList ? ['type' => 'array', 'items' => $ref] : $ref,
                    ],
                ];
            }
            $responses[(string) $resp->status] = $entry;
        }

        if ($responses === []) {
            $responses['200'] = ['description' => 'OK'];
        }

        if ($authAttr instanceof Authenticated && !array_key_exists('401', $responses)) {
            $responses['401'] = [
                'description' => 'Unauthorized',
                'content' => ['application/problem+json' => ['schema' => $schemas->problemDetailsRef()]],
            ];
        }
        if ($hasAuthorize && !array_key_exists('403', $responses)) {
            $responses['403'] = [
                'description' => 'Forbidden',
                'content' => ['application/problem+json' => ['schema' => $schemas->problemDetailsRef()]],
            ];
        }
        if ($hasDto && !array_key_exists('422', $responses)) {
            $responses['422'] = [
                'description' => 'Validation failed',
                'content' => ['application/problem+json' => ['schema' => $schemas->problemDetailsRef()]],
            ];
        }
        if ($route->rateLimit !== null && !array_key_exists('429', $responses)) {
            $responses['429'] = [
                'description' => 'Too Many Requests',
                'content' => ['application/problem+json' => ['schema' => $schemas->problemDetailsRef()]],
            ];
        }

        ksort($responses);
        $operation['responses'] = $responses;

        return $operation;
    }

    /**
     * @param \ReflectionClass<object> $classRef
     * @param array<string, array{name:string, description?:string}> $tagsIndex
     *
     * @return list<string>
     */
    private function resolveTags(
        \ReflectionClass $classRef,
        \ReflectionMethod $methodRef,
        ?OpenApiOperation $opAttr,
        array &$tagsIndex,
    ): array {
        $tags = [];

        foreach ([$classRef->getAttributes(OpenApiTag::class), $methodRef->getAttributes(OpenApiTag::class)] as $attrs) {
            foreach ($attrs as $attr) {
                /** @var OpenApiTag $tag */
                $tag = $attr->newInstance();
                $tags[] = $tag->name;
                $tagsIndex[$tag->name] ??= $tag->description !== null
                    ? ['name' => $tag->name, 'description' => $tag->description]
                    : ['name' => $tag->name];
            }
        }

        if ($opAttr !== null && $opAttr->tags !== []) {
            foreach ($opAttr->tags as $tagName) {
                $tags[] = $tagName;
                $tagsIndex[$tagName] ??= ['name' => $tagName];
            }
        }

        if ($tags === []) {
            $fallback = preg_replace('/Controller$/', '', $classRef->getShortName()) ?: $classRef->getShortName();
            $tags[] = $fallback;
            $tagsIndex[$fallback] ??= ['name' => $fallback];
        }

        return array_values(array_unique($tags));
    }

    /**
     * Converts NeoFramework path syntax (`/users/{id:\d+}/{tab?:[a-z]+}`) into
     * OpenAPI path template syntax (`/users/{id}/{tab}`) plus placeholder metadata.
     *
     * @return array{0:string, 1:array<string, array{optional:bool, pattern:?string}>}
     */
    private static function normalizePath(string $path): array
    {
        $placeholders = [];
        $normalized = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)(\?)?(?::([^}]+))?\}/',
            static function (array $m) use (&$placeholders): string {
                $name = $m[1];
                $optional = ($m[2] ?? '') === '?';
                $pattern = isset($m[3]) ? $m[3] : null;
                $placeholders[$name] = ['optional' => $optional, 'pattern' => $pattern];

                return '{' . $name . '}';
            },
            $path,
        ) ?? $path;

        return [$normalized, $placeholders];
    }

    /** @param array<string, array<string, mixed>> $securitySchemes */
    private static function registerSecurityScheme(string $guard, array &$securitySchemes): string
    {
        return match ($guard) {
            'bearer' => (static function () use (&$securitySchemes): string {
                $securitySchemes['bearerAuth'] = [
                    'type' => 'http',
                    'scheme' => 'bearer',
                ];

                return 'bearerAuth';
            })(),
            'jwt' => (static function () use (&$securitySchemes): string {
                $securitySchemes['jwtAuth'] = [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'bearerFormat' => 'JWT',
                ];

                return 'jwtAuth';
            })(),
            'session' => (static function () use (&$securitySchemes): string {
                $securitySchemes['sessionCookie'] = [
                    'type' => 'apiKey',
                    'in' => 'cookie',
                    'name' => session_name() ?: 'PHPSESSID',
                ];

                return 'sessionCookie';
            })(),
            default => (static function () use ($guard, &$securitySchemes): string {
                $schemeName = $guard . 'Auth';
                $securitySchemes[$schemeName] = [
                    'type' => 'http',
                    'scheme' => 'bearer',
                ];

                return $schemeName;
            })(),
        };
    }

    private static function defaultOperationId(string $shortController, string $action, string $method): string
    {
        $base = lcfirst(preg_replace('/Controller$/', '', $shortController) ?: $shortController);

        return strtolower($method) . '.' . $base . '.' . $action;
    }
}
