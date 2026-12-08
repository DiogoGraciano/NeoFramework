<?php
declare(strict_types=1);

namespace NeoFramework\ImageImagick;

use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use NeoFramework\Core\Storage\ImageProcessorInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Processador de imagem sobre `ext-imagick` com saída WebP ou AVIF.
 *
 * Inspeciona cabeçalho e dimensões via `ping()` antes de decodificar pixels
 * (proteção contra pixel bombs) e sempre reencoda a imagem após remover EXIF,
 * IPTC e perfis embutidos.
 */
final readonly class ImagickImageProcessor implements ImageProcessorInterface
{
    private const SUPPORTED = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/heic',
    ];
    private const OUTPUT_FORMATS = ['webp', 'avif'];
    private const DEFAULT_MAX_PIXELS = 50_000_000;

    private string $outputFormat;
    private ImagickDriverInterface $driver;

    public function __construct(
        private int $quality = 82,
        private int $maxPixels = self::DEFAULT_MAX_PIXELS,
        string $outputFormat = 'webp',
        ?ImagickDriverInterface $driver = null,
    ) {
        if ($quality < 0 || $quality > 100) {
            throw new InvalidArgumentException('A qualidade deve estar entre 0 e 100.');
        }

        if ($maxPixels < 1) {
            throw new InvalidArgumentException('O limite de pixels deve ser positivo.');
        }

        $normalizedFormat = strtolower($outputFormat);
        if (!in_array($normalizedFormat, self::OUTPUT_FORMATS, true)) {
            throw new InvalidArgumentException("Formato de saída não suportado: '{$outputFormat}'. Utilize 'webp' ou 'avif'.");
        }

        $this->outputFormat = $normalizedFormat;
        $this->driver = $driver ?? new NativeImagickDriver();
    }

    public function supports(string $mimeType): bool
    {
        return in_array(strtolower($mimeType), self::SUPPORTED, true);
    }

    public function process(StreamInterface $source, int $maxWidth, int $maxHeight): StreamInterface
    {
        if ($maxWidth < 1 || $maxHeight < 1) {
            throw new InvalidArgumentException('As dimensões máximas devem ser positivas.');
        }

        if ($source->isSeekable()) {
            $source->rewind();
        }

        $contents = $source->getContents();
        if ($contents === '') {
            throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
        }

        $info = $this->driver->ping($contents);
        $width = $info['width'];
        $height = $info['height'];
        $mime = strtolower($info['mime']);

        if ($width < 1 || $height < 1 || !$this->supports($mime)) {
            throw new RuntimeException('O conteúdo enviado não é uma imagem reconhecível.');
        }

        if ($width * $height > $this->maxPixels) {
            throw new RuntimeException('As dimensões da imagem excedem o limite máximo de pixels permitido.');
        }

        $scale = min($maxWidth / $width, $maxHeight / $height, 1.0);
        $targetWidth = (int) max(1, round($width * $scale));
        $targetHeight = (int) max(1, round($height * $scale));

        $encoded = $this->driver->transform(
            $contents,
            $targetWidth,
            $targetHeight,
            $this->outputFormat,
            $this->quality,
        );

        return Utils::streamFor($encoded);
    }
}
