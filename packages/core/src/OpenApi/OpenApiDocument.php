<?php
declare(strict_types=1);

namespace NeoFramework\Core\OpenApi;

use GuzzleHttp\Psr7\Utils;
use NeoFramework\Core\Response;
use NeoFramework\Core\Template;

/** Convenience HTTP responses for serving an OpenAPI 3.1 document and Swagger UI. */
final class OpenApiDocument
{
    private function __construct()
    {
    }

    /** @param array<string, mixed> $spec */
    public static function jsonResponse(array $spec): Response
    {
        $body = json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return (new Response())
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/openapi+json; charset=utf-8')
            ->withBody(Utils::streamFor($body));
    }

    public static function swaggerUiResponse(
        string $specUrl = '/openapi.json',
        string $title = 'API Documentation',
        string $swaggerUiVersion = '5.18.2',
    ): Response {
        $safeTitle = Template::escapeHtml($title);
        $safeVersion = Template::escapeHtml($swaggerUiVersion);
        $safeUrlJson = json_encode($specUrl, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $html = <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <title>{$safeTitle}</title>
              <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@{$safeVersion}/swagger-ui.css">
            </head>
            <body>
              <div id="swagger-ui"></div>
              <script src="https://unpkg.com/swagger-ui-dist@{$safeVersion}/swagger-ui-bundle.js"></script>
              <script>
                window.onload = function () {
                  window.ui = SwaggerUIBundle({
                    url: {$safeUrlJson},
                    dom_id: '#swagger-ui',
                    deepLinking: true
                  });
                };
              </script>
            </body>
            </html>
            HTML;

        return (new Response())
            ->withStatus(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withBody(Utils::streamFor($html));
    }
}
