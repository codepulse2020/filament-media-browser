<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser\Forms\Components;

use Closure;
use CodePulse2020\FilamentMediaBrowser\MediaProfile;
use CodePulse2020\FilamentMediaBrowser\MediaScope;
use CodePulse2020\FilamentMediaBrowser\MediaStorage;
use Filament\Forms\Components\Field;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MediaPicker extends Field
{
    protected string $view = 'filament-media-browser::forms.components.media-picker';

    protected string|Closure|null $mediaType = null;

    protected string|Closure|null $profile = null;

    protected bool|Closure $isMultiple = false;

    protected int|Closure|null $maxItems = null;

    protected int|Closure|null $minItems = null;

    protected bool|Closure $isReorderable = true;

    protected bool|Closure|null $shouldStoreAsUrl = null;

    protected bool|Closure $shouldStoreReference = false;

    protected int|Closure $gridColumns = 5;

    public function mediaType(string|Closure|null $type): static
    {
        $this->mediaType = $type;

        return $this;
    }

    /**
     * The media-upload profile to browse and upload with. Its disk and
     * directory decide where files live; null uses the configured default.
     */
    public function profile(string|Closure|null $profile): static
    {
        $this->profile = $profile;

        return $this;
    }

    public function multiple(bool|Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function maxItems(int|Closure|null $count): static
    {
        $this->maxItems = $count;

        return $this;
    }

    public function minItems(int|Closure|null $count): static
    {
        $this->minItems = $count;

        return $this;
    }

    public function reorderable(bool|Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    public function gridColumns(int|Closure $gridColumns): static
    {
        $this->gridColumns = $gridColumns;

        return $this;
    }

    public function storeAsUrl(bool|Closure $condition = true): static
    {
        $this->shouldStoreAsUrl = $condition;

        return $this;
    }

    public function storePath(bool|Closure $condition = true): static
    {
        $this->shouldStoreAsUrl = fn (): bool => ! $this->evaluate($condition);

        return $this;
    }

    public function storeReference(bool|Closure $condition = true): static
    {
        $this->shouldStoreReference = $condition;

        return $this;
    }

    /** Explicit media type, or the one the profile accepts (image, media or file). */
    public function getMediaType(): string
    {
        $type = $this->evaluate($this->mediaType);

        return in_array($type, MediaProfile::TYPES, true)
            ? $type
            : MediaProfile::defaultType(MediaProfile::rules($this->getProfile() ?? MediaScope::defaultProfile()));
    }

    public function getProfile(): ?string
    {
        return $this->evaluate($this->profile);
    }

    public function isMultiple(): bool
    {
        return $this->evaluate($this->isMultiple);
    }

    public function getMaxItems(): ?int
    {
        return $this->evaluate($this->maxItems);
    }

    public function getMinItems(): ?int
    {
        return $this->evaluate($this->minItems);
    }

    public function isReorderable(): bool
    {
        return $this->evaluate($this->isReorderable);
    }

    public function getGridColumns(): int
    {
        return $this->evaluate($this->gridColumns);
    }

    public function shouldStoreAsUrl(): bool
    {
        $value = $this->evaluate($this->shouldStoreAsUrl);

        if ($value === null) {
            return (bool) config('filament-media-browser.store_as_url', true);
        }

        return $value;
    }

    public function getPreviewBaseUrl(): ?string
    {
        if ($this->shouldStoreAsUrl()) {
            return null;
        }

        $location = MediaProfile::location($this->getProfile() ?? MediaScope::defaultProfile());
        if ($location === null) {
            return null;
        }
        $storage = Storage::disk($location[0]);

        // Use Storage::url() to get the proper base URL for the disk,
        // which correctly handles local, S3, and custom disks.
        $base = $storage->url('');

        return rtrim($base, '/').'/';
    }

    /** @return array<string, string|null> */
    public function getMediaPreviews(): array
    {
        $state = $this->getState();
        $values = is_array($state) ? $state : [$state];
        $paths = array_slice(array_filter($values, fn ($value): bool => is_string($value) && $value !== ''), 0, MediaStorage::selectionLimit());
        if ($paths === []) {
            return [];
        }
        $previews = [];

        try {
            [, $disk, $root] = MediaScope::resolve($this->getProfile());
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return [];
        }

        foreach ($paths as $value) {
            if (preg_match('~\A(?:https?://|/(?!/))~i', $value) === 1) {
                $previews[$value] = $value;

                continue;
            }

            [$valueDisk, $path] = MediaStorage::parseReference($value) ?? [$disk, MediaScope::normalize($value)];
            if ($valueDisk === $disk && $path !== null && $path !== $root && MediaScope::contains($root, $path)) {
                $previews[$value] = MediaStorage::previewUrl($disk, $path);
            }
        }

        return $previews;
    }

    public function getDispatchParams(): array
    {
        $params = [
            'statePath' => $this->getStatePath(),
            'mediaType' => $this->getMediaType(),
            'multiple' => $this->isMultiple(),
            'storeAsUrl' => $this->shouldStoreAsUrl(),
        ];

        $profile = $this->getProfile();

        if ($profile !== null) {
            $params['profile'] = $profile;
        }

        if ($this->evaluate($this->shouldStoreReference)) {
            $params['storeReference'] = true;
        }

        return $params;
    }
}
