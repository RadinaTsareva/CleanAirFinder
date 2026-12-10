<?php

namespace App\Providers\Archive;

use App\DTOs\AirQuality\Archive\ArchivableSourceFile;
use App\Providers\Archive\Contracts\ArchiveObjectStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class LaravelFilesystemArchiveObjectStorage implements ArchiveObjectStorage
{
    public function copyAndVerify(ArchivableSourceFile $file, string $sourcePath): void
    {
        $archiveDisk = Storage::disk(config('air_quality_archive.disk'));
        $archiveObjectKey = $file->remoteArchiveUri ?? $file->localArchiveUri;

        if (! is_file($sourcePath)
            || filesize($sourcePath) !== $file->fileSizeBytes
            || hash_file('sha256', $sourcePath) !== $file->sha256) {
            throw new RuntimeException('The Parquet source file failed size or checksum verification.');
        }

        if ($archiveDisk->exists($archiveObjectKey)
            && $archiveDisk->size($archiveObjectKey) === $file->fileSizeBytes
            && $this->checksum($archiveDisk, $archiveObjectKey) === $file->sha256) {
            return;
        }

        $stream = fopen($sourcePath, 'rb');

        if (! is_resource($stream)) {
            throw new RuntimeException('Could not open the Parquet source file.');
        }

        try {
            $stored = $archiveDisk->put($archiveObjectKey, $stream);
        } finally {
            fclose($stream);
        }

        if (! $stored
            || ! $archiveDisk->exists($archiveObjectKey)
            || $archiveDisk->size($archiveObjectKey) !== $file->fileSizeBytes
            || $this->checksum($archiveDisk, $archiveObjectKey) !== $file->sha256) {
            throw new RuntimeException('The remote Parquet archive failed size or checksum verification.');
        }
    }

    public function restoreToFile(ArchivableSourceFile $file, string $targetPath): void
    {
        $archiveDisk = Storage::disk(config('air_quality_archive.disk'));
        $source = $archiveDisk->readStream($file->remoteArchiveUri ?? $file->localArchiveUri);

        if (! is_resource($source)) {
            throw new RuntimeException('Could not open the archived Parquet object.');
        }

        $target = fopen($targetPath, 'wb');

        if (! is_resource($target)) {
            fclose($source);
            throw new RuntimeException('Could not open a temporary file for the archived Parquet object.');
        }

        try {
            $copiedBytes = stream_copy_to_stream($source, $target);
        } finally {
            fclose($source);
            fclose($target);
        }

        clearstatcache(true, $targetPath);

        if ($copiedBytes !== $file->fileSizeBytes
            || filesize($targetPath) !== $file->fileSizeBytes
            || hash_file('sha256', $targetPath) !== $file->sha256) {
            throw new RuntimeException('The restored Parquet object failed size or checksum verification.');
        }
    }

    private function checksum(object $disk, string $path): ?string
    {
        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            return null;
        }

        $context = hash_init('sha256');

        try {
            hash_update_stream($context, $stream);
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }
}
