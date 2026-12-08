<?php

declare(strict_types=1);

namespace NeoFramework\Core\Http;

use Psr\Http\Message\StreamInterface;

/**
 * Stream PSR-7 em memória respaldado por string PHP.
 *
 * Evita abrir um handle `php://temp` (`fopen`/`fwrite`/`fseek`) em respostas
 * curtas (JSON, texto, HTML), mantendo conformidade total com StreamInterface.
 */
final class StringStream implements StreamInterface
{
    private string $content;
    private int $position = 0;
    private bool $detached = false;

    public function __construct(string $content = '')
    {
        $this->content = $content;
    }

    public function __toString(): string
    {
        return $this->detached ? '' : $this->content;
    }

    public function close(): void
    {
        $this->detach();
    }

    public function detach()
    {
        $this->detached = true;
        $this->content = '';
        $this->position = 0;

        return null;
    }

    public function getSize(): ?int
    {
        return $this->detached ? null : strlen($this->content);
    }

    public function tell(): int
    {
        if ($this->detached) {
            throw new \RuntimeException('Stream is detached.');
        }

        return $this->position;
    }

    public function eof(): bool
    {
        return $this->detached || $this->position >= strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return !$this->detached;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if ($this->detached) {
            throw new \RuntimeException('Stream is detached.');
        }

        $length = strlen($this->content);
        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $length + $offset,
            default => throw new \InvalidArgumentException('Invalid whence value.'),
        };

        if ($target < 0) {
            throw new \RuntimeException('Cannot seek to negative offset.');
        }

        $this->position = $target;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return !$this->detached;
    }

    public function write(string $string): int
    {
        if ($this->detached) {
            throw new \RuntimeException('Stream is detached.');
        }

        $written = strlen($string);
        if ($written === 0) {
            return 0;
        }

        $length = strlen($this->content);
        if ($this->position === $length) {
            $this->content .= $string;
        } elseif ($this->position > $length) {
            $this->content .= str_repeat("\0", $this->position - $length) . $string;
        } else {
            $this->content = substr($this->content, 0, $this->position)
                . $string
                . substr($this->content, $this->position + $written);
        }

        $this->position += $written;

        return $written;
    }

    public function isReadable(): bool
    {
        return !$this->detached;
    }

    public function read(int $length): string
    {
        if ($this->detached) {
            throw new \RuntimeException('Stream is detached.');
        }
        if ($length < 0) {
            throw new \RuntimeException('Length parameter cannot be negative.');
        }
        if ($length === 0 || $this->position >= strlen($this->content)) {
            return '';
        }

        $chunk = substr($this->content, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        if ($this->detached) {
            throw new \RuntimeException('Stream is detached.');
        }

        $length = strlen($this->content);
        if ($this->position >= $length) {
            return '';
        }

        $rest = $this->position === 0 ? $this->content : substr($this->content, $this->position);
        $this->position = $length;

        return $rest;
    }

    public function getMetadata(?string $key = null)
    {
        $meta = [
            'eof' => $this->eof(),
            'seekable' => $this->isSeekable(),
            'readable' => $this->isReadable(),
            'writable' => $this->isWritable(),
        ];

        return $key === null ? $meta : ($meta[$key] ?? null);
    }
}
