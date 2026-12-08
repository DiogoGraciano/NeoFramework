<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Middleware;

use Closure;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Response;
use NeoFramework\Webhooks\Exceptions\InvalidSignatureException;
use NeoFramework\Webhooks\Exceptions\ReplayDetectedException;
use NeoFramework\Webhooks\Exceptions\WebhookException;
use NeoFramework\Webhooks\Incoming\WebhookReceiver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SensitiveParameter;

final readonly class WebhookMiddleware implements MiddlewareInterface
{
    public const string WEBHOOK_ATTRIBUTE = 'neoframework.webhook';

    /**
     * @param string|Closure(ServerRequestInterface): string $secret
     */
    public function __construct(
        private WebhookReceiver $receiver,
        #[SensitiveParameter] private string|Closure $secret,
        private bool $rejectReplaysWithConflict = true,
        private bool $passToHandler = true,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $rawBody = (string) $body;
        if ($body->isSeekable()) {
            $body->rewind();
        } else {
            $request = $request->withBody(new StringStream($rawBody));
        }

        $resolvedSecret = $this->secret instanceof Closure ? ($this->secret)($request) : $this->secret;

        try {
            $webhook = $this->receiver->receive($request, $resolvedSecret, $rawBody);
        } catch (InvalidSignatureException $exception) {
            return Response::fromJson([
                'error' => 'invalid_signature',
                'message' => $exception->getMessage(),
            ], 401);
        } catch (ReplayDetectedException $exception) {
            if ($this->rejectReplaysWithConflict) {
                return Response::fromJson([
                    'error' => 'replay_detected',
                    'message' => $exception->getMessage(),
                ], 409);
            }

            return Response::fromJson([
                'status' => 'duplicate',
                'message' => $exception->getMessage(),
            ], 200);
        } catch (WebhookException $exception) {
            return Response::fromJson([
                'error' => 'invalid_payload',
                'message' => $exception->getMessage(),
            ], 400);
        }

        $enrichedRequest = $request->withAttribute(self::WEBHOOK_ATTRIBUTE, $webhook);

        if ($this->passToHandler) {
            return $handler->handle($enrichedRequest);
        }

        return Response::fromJson([
            'status' => 'accepted',
            'id' => $webhook->id,
            'event' => $webhook->event,
        ], 202);
    }
}
