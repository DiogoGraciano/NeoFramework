<?php

declare(strict_types=1);

namespace NeoFramework\Image;

use GdImage;
use GuzzleHttp\Psr7\Utils;
use NeoFramework\Core\Storage\ImageProcessorInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Processador de imagem sobre a extensão `gd`.
 *
 * Sempre reencoda, mesmo quando a imagem já cabe no limite. Copiar o arquivo
 * original preservaria os metadados EXIF — que costumam trazer coordenadas de
 * onde a foto foi tirada — e manteria o que quer que esteja embutido no
 * arquivo além dos pixels.
 */
final readonly class GdImageProcessor implements ImageProcessorInterface
{
    private const SUPPORTED = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    private const DEFAULT_MAX_PIXELS = 50_000_000;

    public function __construct(
        private int $quality = 82,
        private int $maxPixels = self::DEFAULT_MAX_PIXELS,
    ) {
        if (!extension_loaded('gd')) throw new RuntimeException('A extensão gd é exigida pelo GdImageProcessor.');
        if (!function_exists('imagewebp')) throw new RuntimeException('A extensão gd precisa de suporte a WebP (libwebp).');
        if ($quality < 0 || $quality > 100) throw new \InvalidArgumentException('A qualidade deve estar entre 0 e 100.');
        if ($maxPixels < 1) throw new \InvalidArgumentException('O limite de pixels deve ser positivo.');
    }

    public function supports(string $mimeType): bool
    {
        return in_array(strtolower($mimeType), self::SUPPORTED, true);
    }

    public function process(StreamInterface $source, int $maxWidth, int $maxHeight): StreamInterface
    {
        if ($maxWidth < 1 || $maxHeight < 1) throw new \InvalidArgumentException('As dimensões máximas devem ser positivas.');

        if ($source->isSeekable()) {
            $source->rewind();
        }
        // O GD decodifica a imagem inteira por natureza. O contrato continua
        // recebendo stream para não obrigar o chamador a conhecer esse detalhe
        // do adapter nem a manter uma segunda cópia em memória.
        $contents = $source->getContents();

        $info = @getimagesizefromstring($contents);
        if (!is_array($info) || !$this->supports($info['mime'])) {
            throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
        }

        if (((int) $info[0]) * ((int) $info[1]) > $this->maxPixels) {
            throw new RuntimeException('As dimensões da imagem excedem o limite máximo de pixels permitido.');
        }

        $image = @imagecreatefromstring($contents);
        // Uma string que não é imagem chega aqui como upload malformado, não
        // como bug: devolver erro tipado é melhor que um warning e `false`.
        if (!$image instanceof GdImage) throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');

        $image = $this->orient($image, $contents);
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = min($maxWidth / $width, $maxHeight / $height, 1.0);
        if ($scale < 1.0) {
            $target = $this->scaled($image, (int) max(1, round($width * $scale)), (int) max(1, round($height * $scale)));
        } else {
            // imagewebp() recusa imagens indexadas (GIF / PNG 8-bit palette);
            // normalizar para truecolor + alpha garante encode consistente.
            if (!imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
            $target = $image;
        }

        return $this->encode($target);
    }

    private function scaled(GdImage $image, int $width, int $height): GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        if (!$target instanceof GdImage) throw new RuntimeException('Não foi possível alocar a imagem redimensionada.');

        // Sem isto, um PNG com transparência ganha fundo preto ao ser copiado.
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $target;
    }

    private function encode(GdImage $image): StreamInterface
    {
        $path = tempnam(sys_get_temp_dir(), 'neof-image-');
        if ($path === false) throw new RuntimeException('Não foi possível criar o arquivo temporário da imagem.');

        try {
            if (!imagewebp($image, $path, $this->quality)) throw new RuntimeException('Não foi possível codificar a imagem.');

            $encoded = file_get_contents($path);
            if ($encoded === false) throw new RuntimeException('Não foi possível abrir a imagem codificada.');

            return Utils::streamFor($encoded);
        } finally {
            if (is_file($path)) @unlink($path);
        }
    }

    private function orient(GdImage $image, string $contents): GdImage
    {
        if (!function_exists('exif_read_data') || !str_starts_with($contents, "\xFF\xD8\xFF")) return $image;

        $path = tempnam(sys_get_temp_dir(), 'neof-exif-');
        if ($path === false) return $image;

        try {
            if (file_put_contents($path, $contents) === false) return $image;
            $orientation = @exif_read_data($path, 'IFD0')['Orientation'] ?? 1;
        } finally {
            if (is_file($path)) @unlink($path);
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            5, 8 => imagerotate($image, 90, 0),
            6, 7 => imagerotate($image, -90, 0),
            default => $image,
        };

        if (!$rotated instanceof GdImage || $rotated === $image) return $image;

        return $rotated;
    }
}
