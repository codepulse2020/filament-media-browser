<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser\Livewire;

use CodePulse2020\FilamentMediaBrowser\MediaProfile;
use CodePulse2020\FilamentMediaBrowser\MediaScope;
use CodePulse2020\FilamentMediaBrowser\MediaStorage;
use CodePulse2020\FilamentMediaBrowser\MediaUploadBackend;
use CodePulse2020\FilamentMediaBrowser\UploadRejection;
use CodePulse2020\MediaUpload\Exceptions\RejectedUploadException;
use CodePulse2020\MediaUpload\MediaUploader;
use Illuminate\Contracts\View\View;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\WithFileUploads;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MediaBrowserModal extends Component
{
    use WithFileUploads {
        _startUpload as private startTemporaryUpload;
        _finishUpload as private finishTemporaryUpload;
    }

    #[Locked]
    public bool $isOpen = false;

    #[Locked]
    public string $statePath = '';

    #[Locked]
    public string $mediaType = 'image';

    /**
     * Active type sub-filter within what mediaType permits.
     * One of: 'all', 'image', 'video', 'audio'. Not locked: user-toggled,
     * but validated in setFilter() and harmless if tampered (falls back to 'all').
     */
    public string $filter = 'all';

    public string $search = '';

    #[Locked]
    public string $currentPath = '';

    public string $newFolderName = '';

    #[Locked]
    public bool $multiple = false;

    /** @var array<string> */
    #[Locked]
    public array $selectedFiles = [];

    /** @var array<UploadedFile>|null */
    public mixed $upload = null;

    /**
     * Disk name resolved on open. Locked: never accepted from the frontend.
     */
    #[Locked]
    public string $disk = '';

    /**
     * Root directory resolved on open. Locked: never accepted from the frontend.
     */
    #[Locked]
    public string $directory = '';

    /**
     * Whether to output Storage::url() or the raw path.
     */
    #[Locked]
    public bool $storeAsUrl = true;

    #[Locked]
    public bool $storeReference = false;

    /** @var list<string> */
    #[Locked]
    public array $expandedFolders = [];

    #[Locked]
    public ?string $listingCursor = null;

    /**
     * media-upload profile that defines the disk and root. Locked: chosen on open only.
     */
    #[Locked]
    public string $profile = '';

    private array $listings = [];

    #[On('open-media-browser')]
    public function openBrowser(
        string $statePath = '',
        ?string $mediaType = null,
        bool $multiple = false,
        ?string $profile = null,
        ?bool $storeAsUrl = null,
        bool $storeReference = false,
        ?string $disk = null,
        ?string $directory = null,
    ): void {
        // Removed in 2.0: opening the default profile instead would silently
        // browse and upload somewhere other than the caller asked for.
        abort_if($profile === null && ($disk !== null || $directory !== null), 403, 'The disk and directory parameters were removed. Open a media-upload profile instead.');

        [$profile, $disk, $directory] = MediaScope::resolve($profile);
        $this->closeBrowser();

        $this->profile = $profile;
        $this->statePath = $statePath;
        $this->mediaType = in_array($mediaType, MediaProfile::TYPES, true)
            ? $mediaType
            : MediaProfile::defaultType(MediaProfile::rules($profile));
        $this->multiple = $multiple;
        $this->disk = $disk;
        $this->directory = $directory;
        $this->storeReference = $storeReference;
        $this->storeAsUrl = $storeAsUrl ?? (bool) config('filament-media-browser.store_as_url', true);
        $this->currentPath = $this->directory;
        $this->search = '';
        $this->filter = 'all';
        $this->newFolderName = '';
        $this->selectedFiles = [];
        $this->isOpen = true;
    }

    /**
     * Set the active type sub-filter (validated against the allowed set).
     */
    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, ['all', 'image', 'video', 'audio'], true) ? $filter : 'all';
    }

    /**
     * Type sub-filter options available for the current mediaType.
     * Empty when the mediaType already resolves to a single category
     * (e.g. 'image'), so no meaningless filter is shown.
     *
     * @return array<string>
     */
    public function getFilterOptions(): array
    {
        $categories = match ($this->mediaType) {
            'media' => ['video', 'audio'],
            'file' => ['image', 'video', 'audio'],
            default => [],
        };

        return $categories === [] ? [] : array_merge(['all'], $categories);
    }

    public function getContents(): array
    {
        if (! $this->isOpen) {
            return ['folders' => [], 'files' => [], 'truncated' => false, 'hasNext' => false];
        }

        $storage = $this->storage();
        $listing = $this->listing($storage, $this->currentPath, $this->listingCursor);
        $folders = [];
        $files = [];

        foreach ($listing['entries'] as $entry) {
            $path = $this->profilePath($entry->path(), strict: true);
            if ($path === null || $path !== $entry->path()) {
                continue;
            }

            $name = basename($path);
            if ($entry->isDir()) {
                $folders[] = $name;

                continue;
            }

            if ($this->search !== '' && ! str_contains(mb_strtolower($name), mb_strtolower($this->search))) {
                continue;
            }

            try {
                $mime = ($entry instanceof FileAttributes ? $entry->mimeType() : null) ?? $storage->mimeType($path);
                if (! is_string($mime) || ! $this->matchesMediaType($mime) || ! $this->matchesFilter($mime)) {
                    continue;
                }

                $files[] = [
                    'name' => $name,
                    'path' => $path,
                    'url' => str_starts_with($mime, 'image/') ? MediaStorage::previewUrl($this->disk, $path) : null,
                    'mime' => $mime,
                    'size' => $entry instanceof FileAttributes ? $entry->fileSize() : null,
                    'lastModified' => $entry->lastModified() ?? 0,
                ];
            } catch (RuntimeException $exception) {
                report($exception);
                $this->addError('media', __('filament-media-browser::messages.storage_error'));
            }
        }

        sort($folders);
        usort($files, fn (array $a, array $b): int => ($b['lastModified'] <=> $a['lastModified']) ?: strcmp($a['path'], $b['path']));

        return ['folders' => $folders, 'files' => $files, 'truncated' => $listing['truncated'], 'hasNext' => $listing['next'] !== null];
    }

    /** @return array{entries: array, truncated: bool, next: ?string} */
    protected function listing(FilesystemAdapter $storage, string $path, ?string $cursor = null): array
    {
        $key = $path."\0".$cursor;
        if (! isset($this->listings[$key])) {
            try {
                $this->listings[$key] = MediaStorage::listing($storage, $path, $cursor);
            } catch (RuntimeException $exception) {
                report($exception);
                $this->addError('media', __('filament-media-browser::messages.storage_error'));
                $this->listings[$key] = ['entries' => [], 'truncated' => false, 'next' => null];
            }
        }

        return $this->listings[$key];
    }

    public function firstListingPage(): void
    {
        $this->requireProfile();
        $this->listingCursor = null;
    }

    public function nextListingPage(): void
    {
        $listing = $this->listing($this->storage(), $this->currentPath, $this->listingCursor);
        $this->listingCursor = $listing['next'] ?? $this->listingCursor;
    }

    public function getFolderTree(): array
    {
        return $this->isOpen ? $this->buildFolderTree($this->storage(), $this->directory) : [];
    }

    protected function buildFolderTree(FilesystemAdapter $storage, string $parent): array
    {
        $folders = [];
        $listing = $this->listing($storage, $parent);

        foreach ($listing['entries'] as $entry) {
            $path = $this->profilePath($entry->path(), strict: true);
            if (! $entry->isDir() || $path === null || $path !== $entry->path() || dirname($path) !== $parent) {
                continue;
            }

            $expanded = in_array($path, $this->expandedFolders, true);
            $folders[] = [
                'name' => basename($path),
                'path' => $path,
                'children' => $expanded ? $this->buildFolderTree($storage, $path) : [],
                'expanded' => $expanded,
            ];
        }

        usort($folders, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $folders;
    }

    public function toggleFolder(string $path): void
    {
        $this->requireProfile();
        $path = $this->profilePath($path, strict: true);
        if ($path === null) {
            return;
        }
        MediaStorage::assertLocalPath(Storage::disk($this->disk), $path);

        if (in_array($path, $this->expandedFolders, true)) {
            $this->expandedFolders = array_values(array_filter(
                $this->expandedFolders,
                fn (string $expanded): bool => ! MediaScope::contains($path, $expanded),
            ));

            return;
        }

        $this->expandedFolders = array_slice([...$this->expandedFolders, $path], -8);
    }

    /**
     * Get stats for the current directory.
     *
     * @return array{files: int, folders: int}
     */
    public function getDirectoryStats(array $contents): array
    {
        return [
            'files' => count($contents['files']),
            'folders' => count($contents['folders']),
        ];
    }

    /**
     * Number of currently loaded descendants in the sidebar tree.
     *
     * @param  array<array{name: string, path: string, children: array}>  $tree
     */
    public function getFolderCount(array $tree): int
    {
        $count = count($tree);

        foreach ($tree as $node) {
            $count += $this->getFolderCount($node['children']);
        }

        return $count;
    }

    /**
     * Get metadata for the last selected file (single select or last toggled in multi).
     *
     * @return array{name: string, size: string, dimensions: string|null}|null
     */
    public function getSelectedFileInfo(): ?array
    {
        if (! $this->isOpen || $this->selectedFiles === []) {
            return null;
        }

        $storage = $this->storage();
        $path = $this->profilePath(end($this->selectedFiles), strict: true);
        if ($path === null) {
            return null;
        }

        MediaStorage::assertLocalPath($storage, $path);
        if (! $storage->fileExists($path)) {
            return null;
        }
        $size = $storage->size($path);
        $dimensions = null;
        if ($size <= 262144 && str_starts_with((string) $storage->mimeType($path), 'image/')) {
            $stream = $storage->readStream($path);
            if (is_resource($stream)) {
                try {
                    $bytes = stream_get_contents($stream, 262144);
                    $image = $bytes === false ? false : @getimagesizefromstring($bytes);
                    if ($image !== false) {
                        $dimensions = $image[0].'×'.$image[1];
                    }
                } finally {
                    fclose($stream);
                }
            }
        }

        return [
            'name' => basename($path),
            'size' => MediaStorage::formatBytes($size),
            'dimensions' => $dimensions,
        ];
    }

    public function navigateToPath(string $path): void
    {
        $this->requireProfile();
        $path = $this->profilePath($path);
        if ($path !== null) {
            MediaStorage::assertLocalPath(Storage::disk($this->disk), $path);
            $this->currentPath = $path;
            $this->listingCursor = null;
        }
    }

    public function navigateToFolder(string $folder): void
    {
        if (! str_contains($folder, '/')) {
            $this->navigateToPath($this->currentPath.'/'.$folder);
        }
    }

    public function navigateUp(): void
    {
        $this->requireProfile();
        if ($this->currentPath !== $this->directory) {
            $this->navigateToPath(dirname($this->currentPath));
        }
    }

    public function navigateToBreadcrumb(int $index): void
    {
        $parts = $this->getBreadcrumbs();
        if (array_key_exists($index, $parts)) {
            $this->navigateToPath(implode('/', array_slice($parts, 0, $index + 1)));
        }
    }

    /**
     * @return array<string>
     */
    public function getBreadcrumbs(): array
    {
        if ($this->directory === '' || $this->currentPath === '') {
            return [];
        }

        return $this->currentPath === $this->directory
            ? [$this->directory]
            : [$this->directory, ...explode('/', substr($this->currentPath, strlen($this->directory) + 1))];
    }

    public function createFolder(): void
    {
        $storage = $this->storage('write');
        abort_unless(MediaStorage::supportsEmptyFolders($this->disk, $storage), 403);
        $name = Str::slug($this->newFolderName);

        if ($name === '') {
            return;
        }

        $path = $this->profilePath($this->currentPath.'/'.$name, strict: true);
        if ($path === null) {
            return;
        }
        MediaStorage::assertLocalPath($storage, $path);
        if ($this->write(fn (): bool => MediaStorage::write($storage, fn (): bool => $storage->makeDirectory($path), directory: true) && $storage->directoryExists($path))) {
            $this->newFolderName = '';
        }
    }

    public function selectFile(string $path): void
    {
        $storage = $this->storage();
        if ($this->multiple) {
            $this->toggleFile($path);

            return;
        }

        if ($this->dispatchFileSelected($storage, $path)) {
            $this->closeBrowser();
        }
    }

    public function toggleFile(string $path): void
    {
        $this->requireProfile();
        $path = $this->profilePath($path, strict: true);
        if (! $this->multiple || $path === null) {
            return;
        }

        if (in_array($path, $this->selectedFiles, true)) {
            $this->selectedFiles = array_values(array_diff($this->selectedFiles, [$path]));
            $this->resetErrorBag('media');

            return;
        }

        $limit = MediaStorage::selectionLimit();
        if (count($this->selectedFiles) >= $limit) {
            $this->addError('media', __('filament-media-browser::messages.selection_limit_reached', ['limit' => $limit]));

            return;
        }

        $this->selectedFiles[] = $path;
    }

    public function confirmSelection(): void
    {
        $storage = $this->storage();
        $remaining = [];
        foreach ($this->selectedFiles as $path) {
            if (! $this->dispatchFileSelected($storage, $path)) {
                $remaining[] = $path;
            }
        }

        if ($remaining === []) {
            $this->closeBrowser();
        } else {
            $this->selectedFiles = $remaining;
        }
    }

    protected function dispatchFileSelected(FilesystemAdapter $storage, string $path): bool
    {
        $path = $this->profilePath($path, strict: true);
        if ($path === null) {
            return false;
        }
        MediaStorage::assertLocalPath($storage, $path);

        try {
            if (! $storage->fileExists($path)) {
                return false;
            }

            $mime = $storage->mimeType($path) ?: '';
            if (! $this->matchesMediaType($mime)) {
                return false;
            }

            $value = match (true) {
                $this->storeReference => MediaStorage::reference($this->disk, $path),
                $this->storeAsUrl => MediaStorage::publicUrl($this->disk, $path),
                default => $path,
            };
            if ($value === null) {
                $this->addError('media', __('filament-media-browser::messages.private_requires_reference'));

                return false;
            }

            $size = $storage->size($path);
        } catch (RuntimeException $exception) {
            report($exception);
            $this->addError('media', __('filament-media-browser::messages.storage_error'));

            return false;
        }

        $name = pathinfo($path, PATHINFO_FILENAME);
        if (str_starts_with($mime, 'image/') && (! $this->storeAsUrl || $this->storeReference)) {
            $this->dispatch('media-preview-resolved', statePath: $this->statePath, value: $value, preview: MediaStorage::previewUrl($this->disk, $path));
        }

        $this->dispatch(
            'media-selected',
            statePath: $this->statePath,
            url: $value,
            alt: $name,
            title: $name,
            filename: basename($path),
            extension: strtoupper(pathinfo($path, PATHINFO_EXTENSION)),
            size: $size,
            mime: $mime,
        );

        return true;
    }

    /**
     * Auto-upload when files are selected.
     */
    public function updatedUpload(): void
    {
        $this->uploadFile();
    }

    #[Renderless]
    public function _startUpload($name, $fileInfo, $isMultiple)
    {
        $this->requireProfile('write');
        abort_unless($name === 'upload', 403);
        $this->startTemporaryUpload($name, $fileInfo, $isMultiple);
    }

    public function _finishUpload($name, $tmpPath, $isMultiple, $append = null)
    {
        $this->requireProfile('write');
        abort_unless($name === 'upload', 403);
        if ($append === null) {
            $this->finishTemporaryUpload($name, $tmpPath, $isMultiple);
        } else {
            $this->finishTemporaryUpload($name, $tmpPath, $isMultiple, $append);
        }
    }

    public function uploadFile(): void
    {
        $this->requireProfile('write');
        $this->resetErrorBag(['media', 'upload']);

        $this->validate([
            'upload' => ['required', 'array', 'max:20'],
            'upload.*' => ['required', 'file'],
        ]);

        try {
            $backend = MediaUploadBackend::forProfile($this->profile, $this->disk, $this->directory);
        } catch (RuntimeException $exception) {
            report($exception);
            $this->reset('upload');
            $this->addError('upload', __('filament-media-browser::messages.upload_backend_unavailable'));

            return;
        }

        $rules = MediaProfile::rules($this->profile);
        $mimes = MediaProfile::uploadMimes($rules, $this->mediaType);
        $extensions = MediaProfile::extensionsFor($rules, $mimes);
        $subdirectory = MediaProfile::subdirectoryFor($rules, $this->directory, $this->profilePath($this->currentPath) ?? $this->directory);
        $failed = [];
        $rejected = [];
        $landed = null;
        foreach ($this->upload as $file) {
            // The profile may accept more than this browser shows (e.g. PDFs
            // in an image picker); such a file would be stored but hidden.
            if (! in_array($file->getMimeType(), $mimes, true)) {
                $rejected[] = __('filament-media-browser::messages.upload_rejected', [
                    'file' => $file->getClientOriginalName(),
                    'reason' => UploadRejection::message(RejectedUploadException::MIME_NOT_ALLOWED, $rules, $extensions),
                ]);

                continue;
            }

            $result = null;
            $written = $this->write(function () use ($backend, $file, $subdirectory, &$result): bool {
                $result = $backend->store($file, $subdirectory);

                return true;
            });

            if (! $written) {
                $failed[] = $file->getClientOriginalName();
            } elseif (is_string($result)) {
                $rejected[] = __('filament-media-browser::messages.upload_rejected', [
                    'file' => $file->getClientOriginalName(),
                    'reason' => UploadRejection::message($result, $rules, $extensions),
                ]);
            } else {
                $landed = dirname($result->path);
            }
        }

        $this->reset('upload');
        // media-upload adds the date folder (e.g. year/month): show where the files went.
        if ($landed !== null && $landed !== $this->currentPath) {
            $this->navigateToPath($landed);
            $this->expandFoldersTo(dirname($landed));
        }
        foreach ($rejected as $message) {
            $this->addError('upload', $message);
        }
        if ($failed !== []) {
            $this->addError('upload', __('filament-media-browser::messages.upload_failed', ['files' => implode(', ', $failed)]));
        }
    }

    public function deleteFile(string $path): void
    {
        $storage = $this->storage('write');
        $path = $this->profilePath($path, strict: true);
        if ($path === null) {
            return;
        }
        MediaStorage::assertLocalPath($storage, $path);
        $uploader = app(MediaUploader::class);
        try {
            $deleted = $this->write(fn (): bool => $uploader->delete($path, $this->disk));
        } catch (LogicException) {
            // media-upload refuses files it does not manage or that may be shared.
            $this->addError('media', __('filament-media-browser::messages.file_not_deletable'));

            return;
        }
        if ($deleted) {
            $this->selectedFiles = array_values(array_diff($this->selectedFiles, [$path]));
        }
    }

    public function deleteFolder(string $folder): void
    {
        if (! str_contains($folder, '/')) {
            $this->deleteFolderByPath($this->currentPath.'/'.$folder);
        }
    }

    public function deleteFolderByPath(string $path): void
    {
        $storage = $this->storage('write');
        $path = $this->profilePath($path, strict: true);
        if ($path === null) {
            return;
        }
        MediaStorage::assertLocalPath($storage, $path);
        $this->resetErrorBag('media');
        try {
            $empty = $this->folderIsEmpty($storage, $path);
        } catch (FilesystemException $exception) {
            report($exception);
            $this->addError('media', __('filament-media-browser::messages.storage_error'));

            return;
        }
        // Only empty folders may be removed; files are deleted one by one.
        if (! $empty) {
            $this->addError('media', __('filament-media-browser::messages.folder_not_empty'));

            return;
        }
        if (! $this->write(fn (): bool => $storage->deleteDirectory($path) && ! $storage->directoryExists($path))) {
            return;
        }

        $this->expandedFolders = array_values(array_filter(
            $this->expandedFolders,
            fn (string $expanded): bool => ! MediaScope::contains($path, $expanded),
        ));
        $this->selectedFiles = array_values(array_filter(
            $this->selectedFiles,
            fn (string $selected): bool => ! MediaScope::contains($path, $selected),
        ));
        if (MediaScope::contains($path, $this->currentPath)) {
            $this->currentPath = dirname($path);
            $this->listingCursor = null;
        }
    }

    protected function folderIsEmpty(FilesystemAdapter $storage, string $path): bool
    {
        foreach ($storage->listContents($path, false) as $entry) {
            // Some object stores list the folder marker itself.
            if (trim($entry->path(), '/') !== $path) {
                return false;
            }
        }

        return true;
    }

    public function closeBrowser(): void
    {
        $this->reset('isOpen', 'statePath', 'profile', 'disk', 'directory', 'currentPath', 'selectedFiles', 'upload', 'expandedFolders', 'listingCursor');
        $this->resetErrorBag();
        $this->listings = [];
    }

    public function render(): View
    {
        $contents = $this->getContents();
        $stats = $this->getDirectoryStats($contents);
        $folderTree = $this->getFolderTree();
        $canWrite = $this->canWrite();
        $uploadAccept = $canWrite
            ? implode(',', MediaProfile::uploadMimes(MediaProfile::rules($this->profile), $this->mediaType))
            : '';

        return view('filament-media-browser::livewire.media-browser-modal', [
            'contents' => $contents,
            'breadcrumbs' => $this->getBreadcrumbs(),
            'folderTree' => $folderTree,
            'folderCount' => $this->isOpen ? 1 + $this->getFolderCount($folderTree) : 0,
            'directoryStats' => $stats,
            'selectedFileInfo' => $this->multiple ? null : $this->getSelectedFileInfo(),
            'filterOptions' => $this->getFilterOptions(),
            'canWrite' => $canWrite,
            'uploadAccept' => $uploadAccept,
            'supportsEmptyFolders' => $canWrite && MediaStorage::supportsEmptyFolders($this->disk, Storage::disk($this->disk)),
        ]);
    }

    protected function canWrite(): bool
    {
        if (! $this->isOpen) {
            return false;
        }

        try {
            $this->requireProfile('write');

            return true;
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return false;
        }
    }

    protected function requireProfile(string $operation = 'read'): void
    {
        abort_unless($this->isOpen && $this->profile !== '' && $this->disk !== '' && $this->directory !== '', 403);
        [, $disk, $root] = MediaScope::resolve($this->profile, $operation);
        // The profile's location changed while the browser was open.
        abort_unless($disk === $this->disk && $root === $this->directory, 403);
        abort_unless($this->profilePath($this->currentPath) === $this->currentPath, 403);
    }

    /** Expands the sidebar ancestors of a folder inside the root. */
    protected function expandFoldersTo(string $path): void
    {
        $relative = substr($path, strlen($this->directory) + 1);
        $current = $this->directory;
        foreach (array_filter(explode('/', $relative), fn (string $segment): bool => $segment !== '') as $segment) {
            $current .= '/'.$segment;
            if (! in_array($current, $this->expandedFolders, true)) {
                $this->expandedFolders[] = $current;
            }
        }
        $this->expandedFolders = array_slice($this->expandedFolders, -8);
    }

    protected function storage(string $operation = 'read'): FilesystemAdapter
    {
        $this->requireProfile($operation);
        $storage = Storage::disk($this->disk);
        MediaStorage::assertLocalPath($storage, $this->currentPath);

        return $storage;
    }

    protected function profilePath(string $path, bool $strict = false): ?string
    {
        $path = MediaScope::normalize($path);
        if ($path === null || ! MediaScope::contains($this->directory, $path) || ($strict && $path === $this->directory)) {
            return null;
        }

        return $path;
    }

    protected function write(callable $operation): bool
    {
        $this->resetErrorBag('media');
        try {
            if ($operation()) {
                $this->listings = [];
                $this->listingCursor = null;

                return true;
            }
        } catch (RuntimeException $exception) {
            report($exception);
        }

        $this->addError('media', __('filament-media-browser::messages.storage_error'));

        return false;
    }

    protected function matchesMediaType(string $mime): bool
    {
        return MediaProfile::matchesType($this->mediaType, $mime);
    }

    protected function matchesFilter(string $mime): bool
    {
        return match ($this->filter) {
            'image' => str_starts_with($mime, 'image/'),
            'video' => str_starts_with($mime, 'video/'),
            'audio' => str_starts_with($mime, 'audio/'),
            default => true,
        };
    }
}
