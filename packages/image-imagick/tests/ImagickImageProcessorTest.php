<?php
declare(strict_types=1);

namespace NeoFramework\ImageImagick\Tests;

use GuzzleHttp\Psr7\Utils;
use Imagick;
use InvalidArgumentException;
use NeoFramework\ImageImagick\ImagickDriverInterface;
use NeoFramework\ImageImagick\ImagickImageProcessor;
use NeoFramework\ImageImagick\NativeImagickDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class ImagickImageProcessorTest extends TestCase
{
    #[DataProvider('supportedMimeTypesProvider')]
    public function testSupportsExpectedMimeTypes(string $mimeType, bool $expected): void
    {
        $processor = new ImagickImageProcessor(driver: $this->createSpyDriver(100, 100, 'image/jpeg'));

        self::assertSame($expected, $processor->supports($mimeType));
    }

    /**
     * @return iterable<string, array{0:string,1:bool}>
     */
    public static function supportedMimeTypesProvider(): iterable
    {
        yield 'jpeg' => ['image/jpeg', true];
        yield 'jpeg uppercase' => ['IMAGE/JPEG', true];
        yield 'png' => ['image/png', true];
        yield 'png uppercase' => ['IMAGE/PNG', true];
        yield 'gif' => ['image/gif', true];
        yield 'webp' => ['image/webp', true];
        yield 'avif' => ['image/avif', true];
        yield 'heic' => ['image/heic', true];
        yield 'heic uppercase' => ['IMAGE/HEIC', true];
        yield 'pdf' => ['application/pdf', false];
        yield 'svg' => ['image/svg+xml', false];
        yield 'bmp' => ['image/bmp', false];
        yield 'text' => ['text/plain', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('invalidConstructorOptionsProvider')]
    public function testConstructorRejectsInvalidParameters(int $quality, int $maxPixels, string $outputFormat): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ImagickImageProcessor(
            quality: $quality,
            maxPixels: $maxPixels,
            outputFormat: $outputFormat,
            driver: $this->createSpyDriver(100, 100, 'image/jpeg'),
        );
    }

    /**
     * @return iterable<string, array{0:int,1:int,2:string}>
     */
    public static function invalidConstructorOptionsProvider(): iterable
    {
        yield 'negative quality' => [-1, 50_000_000, 'webp'];
        yield 'quality above 100' => [101, 50_000_000, 'webp'];
        yield 'zero maxPixels' => [82, 0, 'webp'];
        yield 'negative maxPixels' => [82, -10, 'webp'];
        yield 'unsupported jpeg output' => [82, 50_000_000, 'jpeg'];
        yield 'unsupported png output' => [82, 50_000_000, 'png'];
        yield 'empty output format' => [82, 50_000_000, ''];
    }

    #[DataProvider('invalidTargetDimensionsProvider')]
    public function testProcessRejectsNonPositiveTargetDimensions(int $maxWidth, int $maxHeight): void
    {
        $processor = new ImagickImageProcessor(driver: $this->createSpyDriver(100, 100, 'image/jpeg'));

        $this->expectException(InvalidArgumentException::class);

        $processor->process(Utils::streamFor('image-bytes'), $maxWidth, $maxHeight);
    }

    /**
     * @return iterable<string, array{0:int,1:int}>
     */
    public static function invalidTargetDimensionsProvider(): iterable
    {
        yield 'zero width' => [0, 100];
        yield 'zero height' => [100, 0];
        yield 'negative width' => [-5, 100];
        yield 'negative height' => [100, -1];
    }

    public function testPixelBombIsRejectedBeforeTransformIsInvoked(): void
    {
        $driver = $this->createSpyDriver(width: 10_000, height: 5_001, mime: 'image/png');
        $processor = new ImagickImageProcessor(driver: $driver);

        try {
            $processor->process(Utils::streamFor('huge-png-header'), 800, 800);
            self::fail('Expected RuntimeException for pixel bomb exceeding default 50M pixel limit.');
        } catch (RuntimeException $e) {
            self::assertSame(1, $driver->pingCalls);
            self::assertSame(0, $driver->transformCalls);
            self::assertStringContainsString('pixels', strtolower($e->getMessage()));
        }
    }

    public function testCustomMaxPixelsAndOverflowingDimensionsAreBlockedBeforeTransform(): void
    {
        $customDriver = $this->createSpyDriver(width: 1_001, height: 1_000, mime: 'image/heic');
        $customProcessor = new ImagickImageProcessor(maxPixels: 1_000_000, driver: $customDriver);

        try {
            $customProcessor->process(Utils::streamFor('heic-bytes'), 800, 800);
            self::fail('Expected RuntimeException when image exceeds custom maxPixels.');
        } catch (RuntimeException) {
            self::assertSame(1, $customDriver->pingCalls);
            self::assertSame(0, $customDriver->transformCalls);
        }

        $overflowDriver = $this->createSpyDriver(width: 100_000_000, height: 100_000_000, mime: 'image/jpeg');
        $overflowProcessor = new ImagickImageProcessor(driver: $overflowDriver);

        try {
            $overflowProcessor->process(Utils::streamFor('overflow-jpeg'), 800, 800);
            self::fail('Expected RuntimeException for overflowing pixel bomb dimensions.');
        } catch (RuntimeException) {
            self::assertSame(1, $overflowDriver->pingCalls);
            self::assertSame(0, $overflowDriver->transformCalls);
        }
    }

    public function testImageAtExactMaxPixelsBoundaryIsAllowed(): void
    {
        $driver = $this->createSpyDriver(width: 1_000, height: 1_000, mime: 'image/webp');
        $processor = new ImagickImageProcessor(maxPixels: 1_000_000, driver: $driver);

        $result = $processor->process(Utils::streamFor('exact-limit-webp'), 500, 500);

        self::assertSame(1, $driver->pingCalls);
        self::assertSame(1, $driver->transformCalls);
        self::assertSame('encoded-output', (string) $result);
    }

    public function testUnsupportedMimeReportedByPingIsRejectedBeforeTransform(): void
    {
        $driver = $this->createSpyDriver(width: 200, height: 200, mime: 'application/pdf');
        $processor = new ImagickImageProcessor(driver: $driver);

        try {
            $processor->process(Utils::streamFor('%PDF-1.7'), 200, 200);
            self::fail('Expected RuntimeException for unsupported MIME type.');
        } catch (RuntimeException) {
            self::assertSame(1, $driver->pingCalls);
            self::assertSame(0, $driver->transformCalls);
        }
    }

    public function testInvalidDimensionsReportedByPingAreRejectedBeforeTransform(): void
    {
        $driver = $this->createSpyDriver(width: 0, height: 200, mime: 'image/jpeg');
        $processor = new ImagickImageProcessor(driver: $driver);

        try {
            $processor->process(Utils::streamFor('broken-jpeg'), 200, 200);
            self::fail('Expected RuntimeException for zero width reported by ping().');
        } catch (RuntimeException) {
            self::assertSame(1, $driver->pingCalls);
            self::assertSame(0, $driver->transformCalls);
        }
    }

    public function testEmptyStreamIsRejectedBeforeDriverCalls(): void
    {
        $driver = $this->createSpyDriver(width: 100, height: 100, mime: 'image/jpeg');
        $processor = new ImagickImageProcessor(driver: $driver);

        try {
            $processor->process(Utils::streamFor(''), 200, 200);
            self::fail('Expected RuntimeException for empty stream.');
        } catch (RuntimeException) {
            self::assertSame(0, $driver->pingCalls);
            self::assertSame(0, $driver->transformCalls);
        }
    }

    #[DataProvider('scalingCasesProvider')]
    public function testProportionalScalingNeverUpscales(
        int $sourceWidth,
        int $sourceHeight,
        int $maxWidth,
        int $maxHeight,
        int $expectedWidth,
        int $expectedHeight,
    ): void {
        $driver = $this->createSpyDriver(width: $sourceWidth, height: $sourceHeight, mime: 'image/jpeg');
        $processor = new ImagickImageProcessor(driver: $driver);

        $processor->process(Utils::streamFor('raw-jpeg'), $maxWidth, $maxHeight);

        self::assertSame(1, $driver->transformCalls);
        self::assertSame($expectedWidth, $driver->lastTransform['targetWidth'] ?? null);
        self::assertSame($expectedHeight, $driver->lastTransform['targetHeight'] ?? null);
    }

    /**
     * @return iterable<string, array{0:int,1:int,2:int,3:int,4:int,5:int}>
     */
    public static function scalingCasesProvider(): iterable
    {
        yield '1920x1080 into 800x800' => [1920, 1080, 800, 800, 800, 450];
        yield 'wide 1000x100 into 300x300' => [1000, 100, 300, 300, 300, 30];
        yield 'tall 800x1600 into 400x400' => [800, 1600, 400, 400, 200, 400];
        yield 'smaller 320x240 stays 320x240' => [320, 240, 800, 800, 320, 240];
        yield 'exact 800x600 stays 800x600' => [800, 600, 800, 600, 800, 600];
        yield 'extreme aspect clamps minimum 1px' => [10_000, 1, 10, 10, 10, 1];
    }

    public function testSmallerImageStillReencodesToStripExifAndPayloads(): void
    {
        $originalBytes = "fake-jpeg-with-exif\xFF\xE1ExifGPS";
        $driver = $this->createSpyDriver(width: 50, height: 40, mime: 'image/jpeg', encodedOutput: 'reencoded-clean-webp');
        $processor = new ImagickImageProcessor(driver: $driver);

        $output = $processor->process(Utils::streamFor($originalBytes), 200, 200);

        self::assertSame(1, $driver->transformCalls);
        self::assertSame(50, $driver->lastTransform['targetWidth'] ?? null);
        self::assertSame(40, $driver->lastTransform['targetHeight'] ?? null);
        self::assertSame('reencoded-clean-webp', $output->getContents());
        $output->rewind();
        self::assertNotSame($originalBytes, $output->getContents());
    }

    public function testSeekableStreamIsRewoundBeforeReading(): void
    {
        $payload = 'heic-header-and-full-payload';
        $stream = Utils::streamFor($payload);
        $stream->read(12);
        self::assertSame(12, $stream->tell());

        $driver = $this->createSpyDriver(width: 640, height: 480, mime: 'IMAGE/HEIC');
        $processor = new ImagickImageProcessor(driver: $driver);

        $processor->process($stream, 800, 800);

        self::assertSame($payload, $driver->lastPingBlob);
        self::assertSame($payload, $driver->lastTransform['blob'] ?? null);
    }

    public function testNonSeekableStreamIsProcessedWithoutRewind(): void
    {
        $payload = 'non-seekable-avif-bytes';
        $stream = new class ($payload) implements StreamInterface {
            private bool $read = false;

            public function __construct(private readonly string $data)
            {
            }

            public function __toString(): string
            {
                return $this->data;
            }

            public function close(): void
            {
            }

            public function detach()
            {
                return null;
            }

            public function getSize(): int
            {
                return strlen($this->data);
            }

            public function tell(): int
            {
                return $this->read ? strlen($this->data) : 0;
            }

            public function eof(): bool
            {
                return $this->read;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
                throw new RuntimeException('Not seekable.');
            }

            public function rewind(): void
            {
                throw new RuntimeException('Cannot rewind non-seekable stream.');
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read(int $length): string
            {
                $this->read = true;

                return $this->data;
            }

            public function getContents(): string
            {
                $this->read = true;

                return $this->data;
            }

            public function getMetadata(?string $key = null): mixed
            {
                return $key === null ? [] : null;
            }
        };

        $driver = $this->createSpyDriver(width: 400, height: 300, mime: 'image/avif');
        $processor = new ImagickImageProcessor(driver: $driver);

        $result = $processor->process($stream, 800, 800);

        self::assertSame($payload, $driver->lastPingBlob);
        self::assertSame('encoded-output', $result->getContents());
    }

    #[DataProvider('outputFormatsProvider')]
    public function testOutputFormatAndQualityAreForwardedToDriver(
        string $configuredFormat,
        string $expectedFormat,
        int $quality,
    ): void {
        $driver = $this->createSpyDriver(width: 1200, height: 800, mime: 'image/png');
        $processor = new ImagickImageProcessor(
            quality: $quality,
            outputFormat: $configuredFormat,
            driver: $driver,
        );

        $processor->process(Utils::streamFor('png-bytes'), 600, 600);

        self::assertSame($expectedFormat, $driver->lastTransform['format'] ?? null);
        self::assertSame($quality, $driver->lastTransform['quality'] ?? null);
        self::assertSame(600, $driver->lastTransform['targetWidth'] ?? null);
        self::assertSame(400, $driver->lastTransform['targetHeight'] ?? null);
    }

    /**
     * @return iterable<string, array{0:string,1:string,2:int}>
     */
    public static function outputFormatsProvider(): iterable
    {
        yield 'webp default quality' => ['webp', 'webp', 82];
        yield 'avif custom quality' => ['avif', 'avif', 65];
        yield 'uppercase AVIF normalized' => ['AVIF', 'avif', 90];
        yield 'uppercase WEBP min quality' => ['WEBP', 'webp', 0];
        yield 'webp max quality' => ['webp', 'webp', 100];
    }

    public function testNativeImagickDriverThrowsRuntimeExceptionWhenExtensionIsAbsent(): void
    {
        if (extension_loaded('imagick') && class_exists(Imagick::class)) {
            $this->markTestSkipped('ext-imagick está instalada neste ambiente.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('imagick');

        new NativeImagickDriver();
    }

    public function testProcessorDefaultDriverThrowsRuntimeExceptionWhenExtensionIsAbsent(): void
    {
        if (extension_loaded('imagick') && class_exists(Imagick::class)) {
            $this->markTestSkipped('ext-imagick está instalada neste ambiente.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('imagick');

        new ImagickImageProcessor();
    }

    private function createSpyDriver(
        int $width,
        int $height,
        string $mime,
        string $encodedOutput = 'encoded-output',
    ): object {
        return new class ($width, $height, $mime, $encodedOutput) implements ImagickDriverInterface {
            public int $pingCalls = 0;
            public int $transformCalls = 0;
            public ?string $lastPingBlob = null;

            /** @var array{blob?:string,targetWidth?:int,targetHeight?:int,format?:string,quality?:int} */
            public array $lastTransform = [];

            public function __construct(
                private readonly int $width,
                private readonly int $height,
                private readonly string $mime,
                private readonly string $encodedOutput,
            ) {
            }

            public function ping(string $blob): array
            {
                ++$this->pingCalls;
                $this->lastPingBlob = $blob;

                return [
                    'width' => $this->width,
                    'height' => $this->height,
                    'mime' => $this->mime,
                ];
            }

            public function transform(string $blob, int $targetWidth, int $targetHeight, string $format, int $quality): string
            {
                ++$this->transformCalls;
                $this->lastTransform = [
                    'blob' => $blob,
                    'targetWidth' => $targetWidth,
                    'targetHeight' => $targetHeight,
                    'format' => $format,
                    'quality' => $quality,
                ];

                return $this->encodedOutput;
            }
        };
    }
}
