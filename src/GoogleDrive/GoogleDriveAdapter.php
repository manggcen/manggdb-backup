<?php

namespace Manggcen\ManggdbBackup\GoogleDrive;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use Throwable;

/**
 * Disk Laravel untuk Google Drive berbasis path ("folder/sub/file"). Folder dibuat otomatis.
 * Cukup untuk keperluan backup: tulis, baca, daftar, ukuran, hapus.
 */
class GoogleDriveAdapter implements FilesystemAdapter
{
    /** @var array<string, string> path folder => id */
    private array $folders = [];

    public function __construct(private readonly DriveClient $client, private readonly string $rootId = 'root')
    {
        $this->folders[''] = $rootId;
    }

    public function fileExists(string $path): bool
    {
        return $this->file($path) !== null;
    }

    public function directoryExists(string $path): bool
    {
        return $this->folderId($path) !== null;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $this->writeStream($path, $stream, $config);
        } finally {
            fclose($stream);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        try {
            [$dir, $name] = $this->split($path);
            $parent = $this->folderId($dir, create: true);
            $existing = $this->client->findChild($parent, $name, folder: false);
            $this->client->upload($parent, $name, $contents, $existing['id'] ?? null);
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function read(string $path): string
    {
        $stream = $this->readStream($path);
        $contents = (string) stream_get_contents($stream);
        fclose($stream);

        return $contents;
    }

    public function readStream(string $path)
    {
        try {
            $file = $this->file($path) ?? throw new \RuntimeException('file tidak ada');

            return $this->client->download($file['id']);
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function delete(string $path): void
    {
        try {
            if ($file = $this->file($path)) {
                $this->client->delete($file['id']);
            }
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function deleteDirectory(string $path): void
    {
        try {
            if ($id = $this->folderId($path)) {
                $this->client->delete($id);
                foreach (array_keys($this->folders) as $known) {
                    if ($known === trim($path, '/') || str_starts_with($known, trim($path, '/').'/')) {
                        unset($this->folders[$known]);
                    }
                }
            }
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->folderId($path, create: true);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Google Drive tidak mendukung visibility.');
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, 'private');
    }

    public function mimeType(string $path): FileAttributes
    {
        $file = $this->file($path) ?? throw UnableToRetrieveMetadata::mimeType($path, 'file tidak ada');

        return new FileAttributes($path, null, null, null, $file['mimeType'] ?? 'application/octet-stream');
    }

    public function lastModified(string $path): FileAttributes
    {
        $file = $this->file($path) ?? throw UnableToRetrieveMetadata::lastModified($path, 'file tidak ada');

        return new FileAttributes($path, null, null, strtotime((string) ($file['modifiedTime'] ?? '')) ?: null);
    }

    public function fileSize(string $path): FileAttributes
    {
        $file = $this->file($path) ?? throw UnableToRetrieveMetadata::fileSize($path, 'file tidak ada');

        return new FileAttributes($path, (int) ($file['size'] ?? 0));
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $path = trim($path, '/');
        $folderId = $this->folderId($path);
        if ($folderId === null) {
            return;
        }

        foreach ($this->client->children($folderId) as $item) {
            $itemPath = ltrim($path.'/'.$item['name'], '/');

            if (($item['mimeType'] ?? '') === DriveClient::FOLDER_MIME) {
                $this->folders[$itemPath] = $item['id'];
                yield new DirectoryAttributes($itemPath);
                if ($deep) {
                    yield from $this->listContents($itemPath, true);
                }
            } else {
                yield new FileAttributes($itemPath, (int) ($item['size'] ?? 0), null, strtotime((string) ($item['modifiedTime'] ?? '')) ?: null);
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $stream = $this->readStream($source);
            $this->writeStream($destination, $stream, $config);
            fclose($stream);
        } catch (Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    /** @return array<string, mixed>|null */
    private function file(string $path): ?array
    {
        [$dir, $name] = $this->split($path);
        $parent = $this->folderId($dir);

        return $parent === null ? null : $this->client->findChild($parent, $name, folder: false);
    }

    private function folderId(string $path, bool $create = false): ?string
    {
        $path = trim($path, '/');
        if (isset($this->folders[$path])) {
            return $this->folders[$path];
        }

        [$parentPath, $name] = $this->split($path);
        $parentId = $this->folderId($parentPath, $create);
        if ($parentId === null) {
            return null;
        }

        $folder = $this->client->findChild($parentId, $name, folder: true);
        if ($folder === null && ! $create) {
            return null;
        }

        return $this->folders[$path] = $folder['id'] ?? $this->client->createFolder($parentId, $name);
    }

    /** @return array{0: string, 1: string} [folder, nama] */
    private function split(string $path): array
    {
        $path = trim($path, '/');
        $position = strrpos($path, '/');

        return $position === false ? ['', $path] : [substr($path, 0, $position), substr($path, $position + 1)];
    }
}
