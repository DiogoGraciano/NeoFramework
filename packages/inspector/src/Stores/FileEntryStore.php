<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Stores;

use InvalidArgumentException;
use NeoFramework\Inspector\EntryStoreInterface;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorEntry;
use RuntimeException;

/**
 * JSON Lines (JSONL) file-backed entry store.
 */
final readonly class FileEntryStore implements EntryStoreInterface
{
    private string $filePath;

    public function __construct(string $path)
    {
        if (trim($path) === '') {
            throw new InvalidArgumentException('Storage path cannot be empty.');
        }

        if (is_dir($path) || str_ends_with($path, '/') || str_ends_with($path, '\\')) {
            $this->filePath = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . 'inspector-entries.jsonl';
        } elseif (!is_file($path) && pathinfo($path, PATHINFO_EXTENSION) === '') {
            $this->filePath = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . 'inspector-entries.jsonl';
        } else {
            $this->filePath = $path;
        }
    }

    public function path(): string
    {
        return $this->filePath;
    }

    public function record(InspectorEntry $entry): void
    {
        $directory = dirname($this->filePath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create inspector storage directory '{$directory}'.");
        }

        $encoded = json_encode(
            $entry,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        if (@file_put_contents($this->filePath, $encoded . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Unable to write inspector entry to '{$this->filePath}'.");
        }
    }

    public function recent(?EntryType $type = null, int $limit = 50, ?string $tag = null): array
    {
        return EntryQuery::recent($this->readAll(), $type, $limit, $tag);
    }

    public function byBatch(string $batchId): array
    {
        return EntryQuery::byBatch($this->readAll(), $batchId);
    }

    public function find(string $id): ?InspectorEntry
    {
        $entries = $this->readAll();
        for ($i = count($entries) - 1; $i >= 0; $i--) {
            if ($entries[$i]->id === $id) {
                return $entries[$i];
            }
        }

        return null;
    }

    public function prune(int $olderThanTimestamp): int
    {
        if (!is_file($this->filePath)) {
            return 0;
        }

        $handle = @fopen($this->filePath, 'c+b');
        if ($handle === false) {
            throw new RuntimeException("Unable to open inspector storage file '{$this->filePath}' for pruning.");
        }

        $cutoff = (float) $olderThanTimestamp;
        $removed = 0;
        $keptLines = [];

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException("Unable to acquire exclusive lock on '{$this->filePath}'.");
            }

            rewind($handle);
            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                $entry = self::decodeLine($trimmed);
                if ($entry === null) {
                    continue;
                }

                if ($entry->recordedAt < $cutoff) {
                    $removed++;
                    continue;
                }

                $keptLines[] = $trimmed . "\n";
            }

            if ($removed > 0) {
                ftruncate($handle, 0);
                rewind($handle);
                foreach ($keptLines as $keptLine) {
                    fwrite($handle, $keptLine);
                }
                fflush($handle);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return $removed;
    }

    public function clear(): void
    {
        if (!is_file($this->filePath)) {
            return;
        }

        if (@file_put_contents($this->filePath, '', LOCK_EX) === false) {
            throw new RuntimeException("Unable to clear inspector storage file '{$this->filePath}'.");
        }
    }

    /**
     * @return list<InspectorEntry>
     */
    private function readAll(): array
    {
        if (!is_file($this->filePath)) {
            return [];
        }

        $handle = @fopen($this->filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to read inspector storage file '{$this->filePath}'.");
        }

        $entries = [];
        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException("Unable to acquire shared lock on '{$this->filePath}'.");
            }

            while (($line = fgets($handle)) !== false) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                $entry = self::decodeLine($trimmed);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return $entries;
    }

    private static function decodeLine(string $line): ?InspectorEntry
    {
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            return null;
        }

        return InspectorEntry::fromArray($decoded);
    }
}
