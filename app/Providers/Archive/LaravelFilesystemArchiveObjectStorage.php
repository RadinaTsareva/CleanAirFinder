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

        if (! is_file($sourcePath)
            || filesize($sourcePath) !== $file->fileSizeBytes
            || hash_file('sha256', $sourcePath) !== $file->sha256) {
            throw new RuntimeException('The Parquet source file failed size or checksum verification.');
        }

        if ($archiveDisk->exists($file->localArchiveUri)
            && $archiveDisk->size($file->localArchiveUri) === $file->fileSizeBytes
            && $this->checksum($archiveDisk, $file->localArchiveUri) === $file->sha256) {
            return;
        }

        $stream = fopen($sourcePath, 'rb');

        if (! is_resource($stream)) {
            throw new RuntimeException('Could not open the Parquet source file.');
        }

        try {
            $stored = $archiveDisk->put($file->localArchiveUri, $stream);
        } finally {
            fclose($stream);
        }

        if (! $stored
            || ! $archiveDisk->exists($file->localArchiveUri)
            || $archiveDisk->size($file->localArchiveUri) !== $file->fileSizeBytes
            || $this->checksum($archiveDisk, $file->localArchiveUri) !== $file->sha256) {
            throw new RuntimeException('The remote Parquet archive failed size or checksum verification.');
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
