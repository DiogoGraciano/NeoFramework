<?php
declare(strict_types=1);

namespace NeoFramework\ImageImagick;

/**
 * Abstração sobre as operações nativas do ImageMagick (`ext-imagick`),
 * permitindo validar limites de pixels via cabeçalho antes da decodificação
 * e testar o processador sem exigir a extensão carregada em memória.
 */
interface ImagickDriverInterface
{
    /**
     * Inspeciona cabeçalho e dimensões da imagem sem decodificar pixels.
     *
     * @return array{width:int,height:int,mime:string}
     */
    public function ping(string $blob): array;

    /**
     * Decodifica, orienta, remove metadados, redimensiona (quando necessário)
     * e reencoda a imagem no formato e qualidade informados.
     */
    public function transform(string $blob, int $targetWidth, int $targetHeight, string $format, int $quality): string;
}
