<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser;

use CodePulse2020\MediaUpload\Exceptions\InvalidConfigException;
use CodePulse2020\MediaUpload\MediaUploader;
use CodePulse2020\MediaUpload\UploadRules;
use Symfony\Component\Mime\MimeTypes;

/**
 * Reads where a media-upload profile stores its files. The location is defined
 * only by the profile; the browser never chooses a disk or directory itself.
 *
 * @internal
 */
final class MediaProfile
{
    /** @return array{string, string}|null disk and effective root directory (without year/month) */
    public static function location(string $name): ?array
    {
        $rules = self::rules($name);
        $root = $rules === null ? null : MediaScope::normalize($rules->directory);

        return $root === null ? null : [$rules->disk, $root];
    }

    /**
     * The upload sub directory for a browsed folder: its path below the profile
     * root, without trailing date folders (e.g. "2026/11" for "Y/m") because
     * media-upload adds the date folder itself.
     */
    public static function subdirectoryFor(?UploadRules $rules, string $root, string $folder): string
    {
        $relative = $folder === $root ? '' : substr($folder, strlen($root) + 1);
        $format = $rules?->dateDirectory;
        if ($relative === '' || $format === null || $format === '') {
            return $relative;
        }

        $pattern = preg_replace_callback(
            '/[A-Za-z]|[^A-Za-z]+/',
            fn (array $match): string => ctype_alpha($match[0]) ? '\\d+' : preg_quote($match[0], '/'),
            $format,
        );

        return (string) preg_replace('/(?:^|\/)'.$pattern.'\z/', '', $relative);
    }

    public const TYPES = ['image', 'media', 'file'];

    /** Whether a MIME type belongs to a browser media type (image, media or file). */
    public static function matchesType(string $type, string $mime): bool
    {
        return match ($type) {
            'image' => str_starts_with($mime, 'image/'),
            'media' => str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/'),
            default => true,
        };
    }

    /**
     * The media type a profile accepts when a field does not set one: image
     * for image-only profiles, media for video/audio-only ones, file otherwise.
     */
    public static function defaultType(?UploadRules $rules): string
    {
        if ($rules === null || $rules->imagesOnly) {
            return 'image';
        }

        $media = array_filter($rules->mimes, fn (string $mime): bool => self::matchesType('media', $mime));

        return count($media) === count($rules->mimes) ? 'media' : 'file';
    }

    /**
     * MIME types an upload may have: the profile's, narrowed to the media type
     * the browser shows, so nothing is stored that the listing would hide.
     *
     * @return list<string>
     */
    public static function uploadMimes(?UploadRules $rules, string $type): array
    {
        return $rules === null ? [] : array_values(array_filter(
            $rules->mimes,
            fn (string $mime): bool => self::matchesType($type, $mime),
        ));
    }

    /**
     * File extensions accepted for the given MIME types, for messages.
     *
     * @param  list<string>  $mimes
     * @return list<string>
     */
    public static function extensionsFor(?UploadRules $rules, array $mimes): array
    {
        if ($rules === null) {
            return [];
        }

        $guesser = MimeTypes::getDefault();

        return array_values(array_unique(array_filter(
            $rules->extensions,
            fn (string $extension): bool => array_intersect($guesser->getMimeTypes($extension), $mimes) !== [],
        )));
    }

    public static function rules(string $name): ?UploadRules
    {
        try {
            return app(MediaUploader::class)->rules($name);
        } catch (InvalidConfigException) {
            return null;
        }
    }
}
