<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser;

use Aws\CommandInterface;
use Aws\Middleware;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use RuntimeException;

final class MediaStorage
{
    /** Human-readable size, e.g. "512 KB" or "1.5 MB". */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1048576) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / 1048576, 1).' MB';
    }

    public static function selectionLimit(): int
    {
        return max(1, min(500, (int) config('filament-media-browser.selection_limit', 50)));
    }

    /**
     * @return array{entries: list<StorageAttributes>, truncated: bool, next: ?string}
     */
    public static function listing(FilesystemAdapter $storage, string $path, ?string $cursor = null): array
    {
        $limit = max(1, min(500, (int) config('filament-media-browser.listing_limit', 100)));
        if ($storage instanceof AwsS3V3Adapter) {
            return self::objectPage($storage, $path, $limit, $cursor);
        }

        $entries = [];

        foreach ($storage->getDriver()->listContents($path, false) as $entry) {
            if (count($entries) === $limit) {
                return ['entries' => $entries, 'truncated' => true, 'next' => null];
            }

            $entries[] = $entry;
        }

        return ['entries' => $entries, 'truncated' => false, 'next' => null];
    }

    private static function objectPage(AwsS3V3Adapter $storage, string $path, int $limit, ?string $cursor): array
    {
        $prefix = rtrim($storage->path($path), '/').'/';
        $arguments = [
            'Bucket' => $storage->getConfig()['bucket'],
            'Delimiter' => '/',
            'Prefix' => $prefix,
            'MaxKeys' => $limit,
        ];
        if ($cursor !== null) {
            $arguments['ContinuationToken'] = $cursor;
        }

        $page = $storage->getClient()->listObjectsV2($arguments);
        $entries = [];
        foreach ($page['CommonPrefixes'] ?? [] as $folder) {
            if (str_starts_with($folder['Prefix'], $prefix) && $folder['Prefix'] !== $prefix) {
                $entries[] = new DirectoryAttributes($path.'/'.trim(substr($folder['Prefix'], strlen($prefix)), '/'));
            }
        }
        foreach ($page['Contents'] ?? [] as $object) {
            if (str_starts_with($object['Key'], $prefix) && $object['Key'] !== $prefix) {
                $entries[] = new FileAttributes(
                    $path.'/'.substr($object['Key'], strlen($prefix)),
                    isset($object['Size']) ? (int) $object['Size'] : null,
                    lastModified: ($object['LastModified'] ?? null) instanceof \DateTimeInterface
                        ? $object['LastModified']->getTimestamp()
                        : null,
                );
            }
        }

        return ['entries' => $entries, 'truncated' => (bool) ($page['IsTruncated'] ?? false), 'next' => $page['NextContinuationToken'] ?? null];
    }

    public static function assertLocalPath(FilesystemAdapter $storage, string $path): void
    {
        if (! $storage->getAdapter() instanceof LocalFilesystemAdapter) {
            return;
        }

        $current = '';
        foreach (explode('/', $path) as $segment) {
            $current = ltrim($current.'/'.$segment, '/');
            abort_if(is_link($storage->path($current)), 403);
        }
    }

    public static function supportsEmptyFolders(string $disk, FilesystemAdapter $storage): bool
    {
        $capabilities = config('filament-media-browser.empty_folders', []);

        return $capabilities[$disk] ?? ($storage instanceof AwsS3V3Adapter || $storage->getAdapter() instanceof LocalFilesystemAdapter);
    }

    public static function write(FilesystemAdapter $storage, callable $operation, bool $directory = false): bool
    {
        if (! $storage instanceof AwsS3V3Adapter) {
            return $operation();
        }

        $config = $storage->getConfig();
        $options = $config['options'] ?? [];
        $visibility = ($directory ? ($config['directory_visibility'] ?? null) : null) ?? $config['visibility'] ?? 'private';
        if ($visibility === 'public' || isset($options['ACL']) || isset($options['params']['ACL'])) {
            return $operation();
        }

        // Flysystem adds a canned ACL, including on an empty folder marker.
        // Buckets with BucketOwnerEnforced can accept writes without an ACL.
        $middleware = Middleware::mapCommand(static function (CommandInterface $command): CommandInterface {
            if (in_array($command->getName(), ['PutObject', 'CreateMultipartUpload'], true)) {
                unset($command['ACL']);
            }

            return $command;
        });
        $handlers = $storage->getClient()->getHandlerList();
        $handlers->appendInit($middleware);

        try {
            return $operation();
        } finally {
            $handlers->remove($middleware);
        }
    }

    public static function publicUrl(string $disk, string $path): ?string
    {
        if (self::previewMode($disk) !== 'public') {
            return null;
        }

        $storage = Storage::disk($disk);
        self::assertLocalPath($storage, $path);
        if ($storage->getAdapter() instanceof LocalFilesystemAdapter) {
            $path = implode('/', array_map('rawurlencode', explode('/', $path)));
        }

        return $storage->url($path);
    }

    public static function previewUrl(string $disk, string $path): ?string
    {
        try {
            $storage = Storage::disk($disk);
            self::assertLocalPath($storage, $path);
            $resolver = config('filament-media-browser.preview_url_resolver');
            if (is_string($resolver) && class_exists($resolver)) {
                $resolver = app($resolver);
            }
            if (is_callable($resolver)) {
                return $resolver($disk, $path);
            }

            $mode = self::previewMode($disk);
            if ($mode === 'public') {
                return self::publicUrl($disk, $path);
            }

            if ($mode === 'temporary' && $storage->providesTemporaryUrls()) {
                $minutes = max(1, min(60, (int) config('filament-media-browser.preview_ttl', 5)));

                return $storage->temporaryUrl($path, now()->addMinutes($minutes));
            }
        } catch (RuntimeException $exception) {
            report($exception);
        }

        return null;
    }

    private static function previewMode(string $disk): string
    {
        $modes = config('filament-media-browser.preview_modes', []);
        $disks = config('filesystems.disks', []);

        return $modes[$disk] ?? (($disks[$disk]['visibility'] ?? null) === 'public' ? 'public' : 'temporary');
    }

    public static function reference(string $disk, string $path): string
    {
        return 'media://'.rawurlencode($disk).'/'.implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @return array{string, string}|null */
    public static function parseReference(string $value): ?array
    {
        if (! str_starts_with($value, 'media://')) {
            return null;
        }

        [$disk, $path] = array_pad(explode('/', substr($value, 8), 2), 2, '');
        $path = MediaScope::normalize(rawurldecode($path));

        return $disk === '' || $path === null ? null : [rawurldecode($disk), $path];
    }
}
