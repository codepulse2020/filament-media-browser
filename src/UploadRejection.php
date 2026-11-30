<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser;

use CodePulse2020\MediaUpload\Exceptions\RejectedUploadException;
use CodePulse2020\MediaUpload\UploadRules;

/**
 * Turns a media-upload rejection reason into a translated message. The rule
 * values it mentions (size, types, dimensions) come from the profile.
 *
 * @internal
 */
final class UploadRejection
{
    /**
     * @param  list<string>  $extensions  extensions the upload may have
     */
    public static function message(string $reason, ?UploadRules $rules, array $extensions): string
    {
        $key = 'filament-media-browser::messages.upload_reason.';

        return match ($reason) {
            RejectedUploadException::TOO_LARGE, RejectedUploadException::TOO_LARGE_TO_SCAN => $rules === null
                ? __($key.'too_large_unknown')
                : __($key.'too_large', ['max' => MediaStorage::formatBytes($rules->maxSizeKb * 1024)]),
            RejectedUploadException::EXTENSION_MISSING,
            RejectedUploadException::BLOCKED_EXTENSION,
            RejectedUploadException::EXTENSION_NOT_ALLOWED,
            RejectedUploadException::MIME_NOT_ALLOWED,
            RejectedUploadException::EXTENSION_MISMATCH,
            RejectedUploadException::SVG_DISABLED => $extensions === []
                ? __($key.'type_unknown')
                : __($key.'type', ['types' => strtoupper(implode(', ', $extensions))]),
            RejectedUploadException::IMAGE_TOO_LARGE => $rules?->maxWidth === null
                ? __($key.'dimensions_unknown')
                : __($key.'dimensions', ['width' => $rules->maxWidth, 'height' => $rules->maxHeight]),
            RejectedUploadException::EMPTY_FILE, RejectedUploadException::CORRUPT_FILE => __($key.'corrupt'),
            RejectedUploadException::UNSAFE_CONTENT, RejectedUploadException::VIRUS_DETECTED => __($key.'unsafe'),
            RejectedUploadException::INVALID_DIRECTORY => __($key.'invalid_directory'),
            default => __($key.'other'),
        };
    }
}
