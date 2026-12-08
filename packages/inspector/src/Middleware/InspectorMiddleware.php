<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Middleware;

use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Support\Id;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Initializes an isolated inspection batch ID in RequestScopeContext per request.
 */
final readonly class InspectorMiddleware implements MiddlewareInterface
{
    public const string SCOPE_KEY = 'neoframework.inspector.batch_id';
    public const string ATTRIBUTE_NAME = 'neoframework.inspector.batch_id';
    public const string HEADER_NAME = 'X-Inspector-Batch';

    public function __construct(
        private bool $attachHeader = true,
        private string $headerName = self::HEADER_NAME,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $existingScope = RequestScopeContext::current();
        $createdScope = false;
        $createdKey = false;

        if ($existingScope === null) {
            $scope = new RequestScope();
            RequestScopeContext::enter($scope);
            $createdScope = true;
        } else {
            $scope = $existingScope;
        }

        $existingBatchId = $scope->get(self::SCOPE_KEY);
        if (is_string($existingBatchId) && $existingBatchId !== '') {
            $batchId = $existingBatchId;
        } else {
            $requestId = $scope->get('neoframework.request_id');
            $batchId = is_string($requestId) && $requestId !== '' ? $requestId : Id::randomHex(16);
            $scope->set(self::SCOPE_KEY, $batchId);
            $createdKey = true;
        }

        try {
            $response = $handler->handle($request->withAttribute(self::ATTRIBUTE_NAME, $batchId));

            if ($this->attachHeader && $this->headerName !== '') {
                $response = $response->withHeader($this->headerName, $batchId);
            }

            return $response;
        } finally {
            if ($createdScope) {
                $scope->reset();
                RequestScopeContext::leave($scope);
            } elseif ($createdKey) {
                $scope->set(self::SCOPE_KEY, null);
            }
        }
    }
}
