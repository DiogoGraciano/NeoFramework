<?php
declare(strict_types=1);

namespace NeoFramework\ImageImagick;

use Imagick;
use ImagickException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Driver nativo sobre a extensão `ext-imagick` (`\Imagick`).
 *
 * Verifica a disponibilidade da extensão dinamicamente em tempo de execução
 * e sempre libera os buffers do ImageMagick em blocos `finally`.
 */
final readonly class NativeImagickDriver implements ImagickDriverInterface
{
    public function __construct()
    {
        self::assertAvailable();
    }

    /**
     * @return array{width:int,height:int,mime:string}
     */
    public function ping(string $blob): array
    {
        self::assertAvailable();

        if ($blob === '') {
            throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
        }

        $imagick = new Imagick();

        try {
            if (!$imagick->pingImageBlob($blob)) {
                throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
            }

            $width = $imagick->getImageWidth();
            $height = $imagick->getImageHeight();
            $mime = strtolower(trim($imagick->getImageMimeType()));

            if ($width < 1 || $height < 1 || $mime === '') {
                throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
            }

            return [
                'width' => $width,
                'height' => $height,
                'mime' => $mime,
            ];
        } catch (ImagickException $e) {
            throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.', 0, $e);
        } finally {
            $imagick->clear();
            $imagick->destroy();
        }
    }

    public function transform(string $blob, int $targetWidth, int $targetHeight, string $format, int $quality): string
    {
        self::assertAvailable();

        if ($blob === '') {
            throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
        }

        if ($targetWidth < 1 || $targetHeight < 1) {
            throw new InvalidArgumentException('As dimensões de destino devem ser positivas.');
        }

        if ($quality < 0 || $quality > 100) {
            throw new InvalidArgumentException('A qualidade deve estar entre 0 e 100.');
        }

        $imagick = new Imagick();
        $active = $imagick;

        try {
            if (!$imagick->readImageBlob($blob)) {
                throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
            }

            $rawWidth = $imagick->getImageWidth();
            $rawHeight = $imagick->getImageHeight();

            if ($imagick->getNumberImages() > 1) {
                $coalesced = $imagick->coalesceImages();
                $active = $coalesced;
                $imagick->clear();
                $imagick->destroy();
            }

            if (!$active->autoOrient()) {
                throw new RuntimeException('Não foi possível orientar a imagem.');
            }

            if (!$active->stripImage()) {
                throw new RuntimeException('Não foi possível remover os metadados da imagem.');
            }

            $orientedWidth = $active->getImageWidth();
            $orientedHeight = $active->getImageHeight();

            $resizeWidth = $targetWidth;
            $resizeHeight = $targetHeight;
            if ($rawWidth !== $rawHeight && $orientedWidth === $rawHeight && $orientedHeight === $rawWidth) {
                $resizeWidth = $targetHeight;
                $resizeHeight = $targetWidth;
            }

            if ($orientedWidth > $resizeWidth || $orientedHeight > $resizeHeight) {
                if (!$active->thumbnailImage($resizeWidth, $resizeHeight, true)) {
                    throw new RuntimeException('Não foi possível redimensionar a imagem.');
                }
            }

            if (!$active->setImageFormat($format)) {
                throw new RuntimeException("Não foi possível definir o formato de saída '{$format}'.");
            }

            if (!$active->setImageCompressionQuality($quality)) {
                throw new RuntimeException('Não foi possível configurar a qualidade de compressão da imagem.');
            }

            $encoded = $active->getImageBlob();
            if ($encoded === '') {
                throw new RuntimeException('Não foi possível codificar a imagem.');
            }

            return $encoded;
        } catch (ImagickException $e) {
            throw new RuntimeException('Falha ao processar a imagem com Imagick: ' . $e->getMessage(), 0, $e);
        } finally {
            $active->clear();
            $active->destroy();
            if ($active !== $imagick) {
                $imagick->clear();
                $imagick->destroy();
            }
        }
    }

    private static function assertAvailable(): void
    {
        if (!extension_loaded('imagick') || !class_exists(Imagick::class)) {
            throw new RuntimeException('A extensão imagick é exigida pelo NativeImagickDriver.');
        }
    }
}
