<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser;

use CodePulse2020\MediaUpload\Exceptions\InvalidConfigException;
use CodePulse2020\MediaUpload\Exceptions\RejectedUploadException;
use CodePulse2020\MediaUpload\MediaUploader;
use CodePulse2020\MediaUpload\StoredFile;
use CodePulse2020\MediaUpload\UploadBuilder;
use Illuminate\Http\UploadedFile;
use LogicException;
use RuntimeException;

/**
 * Uploads through media-upload. The profile decides where a file is stored;
 * the browser only picks a folder below the profile directory and checks that
 * the result stays inside the profile root it is browsing.
 *
 * @internal
 */
final class MediaUploadBackend
{
    private function __construct(
        private readonly MediaUploader $uploader,
        private readonly UploadBuilder $builder,
        private readonly string $disk,
        private readonly string $root,
    ) {}

    public static function forProfile(string $profile, string $disk, string $root): self
    {
        $uploader = app(MediaUploader::class);

        try {
            return new self($uploader, $uploader->profile($profile), $disk, $root);
        } catch (InvalidConfigException $exception) {
            throw new RuntimeException('The media-upload profile is invalid.', previous: $exception);
        }
    }

    /**
     * @param  string  $subdirectory  folder below the profile directory ('' for the profile directory)
     * @return StoredFile|string the stored file, or the profile's rejection reason code
     */
    public function store(UploadedFile $file, string $subdirectory = ''): StoredFile|string
    {
        try {
            $stored = $this->builder->subdirectory($subdirectory)->store($file);
        } catch (RejectedUploadException $exception) {
            return $exception->reason;
        } catch (InvalidConfigException $exception) {
            throw new RuntimeException('The media-upload pipeline is misconfigured.', previous: $exception);
        }

        $path = MediaScope::normalize($stored->path);
        if ($stored->disk !== $this->disk || $path === null || $path === $this->root || ! MediaScope::contains($this->root, $path)) {
            $this->discard($stored);

            throw new RuntimeException("media-upload stored [{$stored->disk}:{$stored->path}] outside the profile root.");
        }

        return $stored;
    }

    /** Removes a file stored outside the browsed profile root. */
    private function discard(StoredFile $stored): void
    {
        try {
            $this->uploader->delete($stored);
        } catch (LogicException $exception) {
            // A shared content-addressed file stays for its other uploads.
            report($exception);
        }
    }
}
