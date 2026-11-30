<?php

declare(strict_types=1);

use CodePulse2020\FilamentMediaBrowser\Livewire\MediaBrowserModal;
use CodePulse2020\MediaUpload\Events\UploadStored;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public');

    $this->actingAs(new class extends User
    {
        public $email = 'test@example.com';

        public function getAuthIdentifier()
        {
            return 1;
        }
    });
});

/** Registers a public media-upload profile the browser may open. */
function browserProfile(string $name, string $directory, array $policy = [], array $profile = []): void
{
    config()->set([
        'filament-media-browser.profiles.'.$name => $policy,
        'media-upload.profiles.'.$name => $profile + [
            'disk' => 'public',
            'directory' => $directory,
            'visibility' => 'public',
            'mimes' => ['image/jpeg'],
            'max_size' => 1024,
        ],
    ]);
}

// --- Open / Close ---

it('opens the browser with default config', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->assertSet('isOpen', true)
        ->assertSet('statePath', 'data.content')
        ->assertSet('mediaType', 'image')
        ->assertSet('disk', 'public')
        ->assertSet('directory', 'public/media')
        ->assertSet('currentPath', 'public/media');
});

it('opens a registered profile at the location the profile defines', function () {
    browserProfile('uploads', 'uploads');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file', profile: 'uploads')
        ->assertSet('isOpen', true)
        ->assertSet('profile', 'uploads')
        ->assertSet('disk', 'public')
        ->assertSet('directory', 'public/uploads')
        ->assertSet('currentPath', 'public/uploads');
});

it('closes the browser', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content')
        ->call('closeBrowser')
        ->assertSet('isOpen', false);
});

it('normalizes invalid media type to image', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'invalid')
        ->assertSet('mediaType', 'image');
});

// --- File Listing ---

it('lists files in the current directory', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake-image');
    Storage::disk('public')->put('public/media/doc.pdf', 'fake-pdf');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file');

    $contents = $component->viewData('contents');

    expect($contents['files'])->toHaveCount(2);
});

it('filters files by image media type', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake-image');
    Storage::disk('public')->put('public/media/video.mp4', 'fake-video');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image');

    $contents = $component->viewData('contents');

    $file_names = array_column($contents['files'], 'name');
    expect($file_names)->toContain('photo.jpg')
        ->and($file_names)->not->toContain('video.mp4');
});

it('filters files by search term', function () {
    Storage::disk('public')->put('public/media/alpha.jpg', 'fake');
    Storage::disk('public')->put('public/media/beta.jpg', 'fake');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('search', 'alpha');

    $contents = $component->viewData('contents');

    expect($contents['files'])->toHaveCount(1)
        ->and($contents['files'][0]['name'])->toBe('alpha.jpg');
});

it('lists subdirectories', function () {
    Storage::disk('public')->makeDirectory('public/media/photos');
    Storage::disk('public')->makeDirectory('public/media/docs');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file');

    $contents = $component->viewData('contents');

    expect($contents['folders'])->toContain('docs', 'photos');
});

// --- Folder Navigation ---

it('navigates into a subfolder', function () {
    Storage::disk('public')->makeDirectory('public/media/photos');
    Storage::disk('public')->put('public/media/photos/cat.jpg', 'fake');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToFolder', 'photos');

    expect($component->get('currentPath'))->toBe('public/media/photos');

    $contents = $component->viewData('contents');
    expect($contents['files'])->toHaveCount(1)
        ->and($contents['files'][0]['name'])->toBe('cat.jpg');
});

it('navigates up to parent folder', function () {
    Storage::disk('public')->makeDirectory('public/media/photos');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToFolder', 'photos')
        ->assertSet('currentPath', 'public/media/photos')
        ->call('navigateUp')
        ->assertSet('currentPath', 'public/media');
});

it('does not navigate above root directory', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateUp')
        ->assertSet('currentPath', 'public/media');
});

it('navigates via breadcrumb', function () {
    Storage::disk('public')->makeDirectory('public/media/a/b');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToFolder', 'a')
        ->call('navigateToFolder', 'b')
        ->assertSet('currentPath', 'public/media/a/b')
        ->call('navigateToBreadcrumb', 1)
        ->assertSet('currentPath', 'public/media/a')
        ->call('navigateToBreadcrumb', 0)
        ->assertSet('currentPath', 'public/media');
});

it('prevents path traversal on navigateToFolder', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToFolder', '../../etc')
        ->assertSet('currentPath', 'public/media');
});

it('navigates to path via sidebar', function () {
    Storage::disk('public')->makeDirectory('public/media/photos/vacation');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToPath', 'public/media/photos/vacation')
        ->assertSet('currentPath', 'public/media/photos/vacation');
});

it('prevents navigateToPath outside root directory', function () {
    Storage::disk('public')->makeDirectory('secret');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToPath', 'secret')
        ->assertSet('currentPath', 'public/media');
});

it('prevents navigateToPath with path traversal', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToPath', 'public/media/../secret')
        ->assertSet('currentPath', 'public/media');
});

it('returns folder tree structure', function () {
    Storage::disk('public')->makeDirectory('public/media/images');
    Storage::disk('public')->makeDirectory('public/media/images/photos');
    Storage::disk('public')->makeDirectory('public/media/docs');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image');

    $tree = $component->viewData('folderTree');

    $names = array_column($tree, 'name');
    expect($names)->toContain('docs', 'images');

    $images = collect($tree)->firstWhere('name', 'images');
    expect($images['children'])->toBe([]);

    $tree = $component->call('toggleFolder', 'public/media/images')->viewData('folderTree');
    $images = collect($tree)->firstWhere('name', 'images');
    expect(array_column($images['children'], 'name'))->toContain('photos');
});

it('returns directory stats', function () {
    Storage::disk('public')->makeDirectory('public/media/photos');
    Storage::disk('public')->put('public/media/file1.jpg', 'fake');
    Storage::disk('public')->put('public/media/file2.jpg', 'fake');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file');

    $stats = $component->viewData('directoryStats');

    expect($stats['files'])->toBe(2)
        ->and($stats['folders'])->toBe(1);
});

// --- Create Folder ---

it('creates a new folder', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('newFolderName', 'My Photos')
        ->call('createFolder');

    Storage::disk('public')->assertExists('public/media/my-photos');
});

it('ignores empty folder name', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('newFolderName', '')
        ->call('createFolder');

    expect(Storage::disk('public')->directories('public/media'))->toBeEmpty();
});

// --- Upload ---

it('uses the built-in media-upload profile in the default directory', function () {
    Event::fake([UploadStored::class]);
    $file = UploadedFile::fake()->image('test-photo.jpg');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('upload', [$file])
        ->assertHasNoErrors();

    $files = Storage::disk('public')->allFiles('public/media');
    expect($files)->toHaveCount(1)
        ->and(basename($files[0]))->toMatch('/^[0-9a-z]{26}\.jpg$/');
    Event::assertDispatched(UploadStored::class);
});

it('does not open a default profile that media-upload cannot resolve', function () {
    config()->set('filament-media-browser.profile', 'missing-profile');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content')
        ->assertForbidden();
});

it('uploads multiple files at once', function () {
    $file1 = UploadedFile::fake()->image('photo-a.jpg');
    $file2 = UploadedFile::fake()->image('photo-b.jpg');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('upload', [$file1, $file2])
        ->assertHasNoErrors();

    $files = Storage::disk('public')->allFiles('public/media');
    expect($files)->toHaveCount(2);
});

it('preserves an existing file when uploading under the same name', function () {
    Storage::disk('public')->put('public/media/test-photo.jpg', 'existing');

    $file = UploadedFile::fake()->image('test-photo.jpg');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('upload', [$file])
        ->assertHasNoErrors();

    $files = Storage::disk('public')->allFiles('public/media');
    expect($files)->toHaveCount(2)
        ->and(Storage::disk('public')->get('public/media/test-photo.jpg'))->toBe('existing')
        ->and(dirname($files[0]))->toBe('public/media/'.date('Y/m'));
});

it('rejects upload exceeding max file size', function () {
    config()->set('media-upload.profiles.filament-media-browser-public.max_size', 1);

    $file = UploadedFile::fake()->image('big.jpg', 1024, 1024);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('upload', [$file])
        ->assertHasErrors(['upload']);

    expect(Storage::disk('public')->allFiles('public/media'))->toBeEmpty();
});

it('does not publish images with executable extension segments', function () {
    $file = UploadedFile::fake()->image('photo.php.jpg');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser')
        ->set('upload', [$file])
        ->assertHasErrors(['upload']);

    expect(Storage::disk('public')->allFiles('public/media'))->toBeEmpty();
});

// --- Select File ---

it('dispatches media-selected event when selecting a file', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertDispatched('media-selected', fn (string $name, array $params) => $params['statePath'] === 'data.content'
            && str_contains($params['url'], 'photo.jpg')
            && $params['alt'] === 'photo'
        )
        ->assertSet('isOpen', false);
});

it('closes browser after single select', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', multiple: false)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertSet('isOpen', false);
});

it('toggles file selection in multiple mode', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.gallery', mediaType: 'image', multiple: true)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertSet('selectedFiles', ['public/media/photo.jpg'])
        ->assertNotDispatched('media-selected')
        ->assertSet('isOpen', true)
        // Toggle off
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertSet('selectedFiles', []);
});

it('dispatches events on confirmSelection in multiple mode', function () {
    Storage::disk('public')->put('public/media/a.jpg', 'fake');
    Storage::disk('public')->put('public/media/b.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.gallery', mediaType: 'image', multiple: true)
        ->call('selectFile', 'public/media/a.jpg')
        ->call('selectFile', 'public/media/b.jpg')
        ->assertSet('selectedFiles', ['public/media/a.jpg', 'public/media/b.jpg'])
        ->call('confirmSelection')
        ->assertDispatched('media-selected')
        ->assertSet('selectedFiles', [])
        ->assertSet('isOpen', false);
});

it('resets selectedFiles on open', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.gallery', mediaType: 'image', multiple: true)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertSet('selectedFiles', ['public/media/photo.jpg'])
        ->dispatch('open-media-browser', statePath: 'data.gallery', mediaType: 'image', multiple: true)
        ->assertSet('selectedFiles', []);
});

it('dispatches url by default when storeAsUrl is true', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', storeAsUrl: true)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertDispatched('media-selected', fn (string $name, array $params) => str_starts_with($params['url'], 'http') || str_starts_with($params['url'], '/')
        );
});

it('dispatches raw path when storeAsUrl is false', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', storeAsUrl: false)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertDispatched('media-selected', fn (string $name, array $params) => $params['url'] === 'public/media/photo.jpg'
        );
});

it('defaults storeAsUrl to true when not provided', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->assertSet('storeAsUrl', true);
});

it('reads storeAsUrl default from config when not provided', function () {
    config()->set('filament-media-browser.store_as_url', false);

    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->assertSet('storeAsUrl', false)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertDispatched('media-selected', fn (string $name, array $params) => $params['url'] === 'public/media/photo.jpg'
        );
});

it('per-field storeAsUrl overrides config default', function () {
    config()->set('filament-media-browser.store_as_url', false);

    Storage::disk('public')->put('public/media/photo.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', storeAsUrl: true)
        ->assertSet('storeAsUrl', true)
        ->call('selectFile', 'public/media/photo.jpg')
        ->assertDispatched('media-selected', fn (string $name, array $params) => str_starts_with($params['url'], 'http') || str_starts_with($params['url'], '/')
        );
});

it('prevents selecting files outside root directory', function () {
    Storage::disk('public')->put('secret/data.txt', 'secret');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->call('selectFile', 'secret/data.txt')
        ->assertNotDispatched('media-selected');
});

// --- Delete ---

it('deletes a file', function () {
    Storage::disk('public')->put('public/media/to-delete.jpg', 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFile', 'public/media/to-delete.jpg');

    Storage::disk('public')->assertMissing('public/media/to-delete.jpg');
});

it('prevents deleting files outside root directory', function () {
    Storage::disk('public')->put('secret/important.txt', 'secret');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->call('deleteFile', 'secret/important.txt');

    Storage::disk('public')->assertExists('secret/important.txt');
});

it('deletes an empty folder in the current folder', function () {
    Storage::disk('public')->makeDirectory('public/media/old-folder');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFolder', 'old-folder');

    expect(Storage::disk('public')->directories('public/media'))->not->toContain('public/media/old-folder');
});

it('prevents deleting folders outside root directory', function () {
    Storage::disk('public')->makeDirectory('other/secret');
    Storage::disk('public')->makeDirectory('public/media');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->call('deleteFolder', '../other/secret');

    // The folder name contains ".." so it should be rejected by path check
    Storage::disk('public')->assertExists('other/secret');
});

it('deletes an empty folder by path from sidebar', function () {
    Storage::disk('public')->makeDirectory('public/media/photos/vacation');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFolderByPath', 'public/media/photos/vacation')
        ->assertHasNoErrors();

    expect(Storage::disk('public')->directoryExists('public/media/photos/vacation'))->toBeFalse();
});

it('refuses to delete a folder that still contains files or folders', function (string $content) {
    Storage::disk('public')->put($content, 'fake');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFolderByPath', 'public/media/photos')
        ->assertHasErrors(['media']);

    Storage::disk('public')->assertExists($content);
})->with([
    'a file' => 'public/media/photos/img.jpg',
    'a nested file' => 'public/media/photos/vacation/img.jpg',
]);

it('navigates to parent when deleting current folder from sidebar', function () {
    Storage::disk('public')->makeDirectory('public/media/photos');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToPath', 'public/media/photos')
        ->assertSet('currentPath', 'public/media/photos')
        ->call('deleteFolderByPath', 'public/media/photos')
        ->assertSet('currentPath', 'public/media');
});

it('prevents deleting root directory from sidebar', function () {
    Storage::disk('public')->makeDirectory('public/media');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFolderByPath', 'public/media');

    Storage::disk('public')->assertExists('public/media');
});

it('prevents deleteFolderByPath outside root directory', function () {
    Storage::disk('public')->makeDirectory('secret');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFolderByPath', 'secret');

    Storage::disk('public')->assertExists('secret');
});

// --- Profile Validation ---

it('rejects an unknown profile', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'missing-profile')
        ->assertForbidden();
});

it('rejects a profile whose disk is not configured', function () {
    browserProfile('elsewhere', 'elsewhere', profile: ['disk' => 'missing-disk']);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'elsewhere')
        ->assertForbidden();
});

it('blocks direct frontend modification of profile property', function () {
    expect(fn () => Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('profile', 'other')
    )->toThrow(CannotUpdateLockedPropertyException::class);
});

it('blocks direct frontend modification of disk property', function () {
    expect(fn () => Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('disk', 'local')
    )->toThrow(CannotUpdateLockedPropertyException::class);
});

it('blocks direct frontend modification of directory property', function () {
    expect(fn () => Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('directory', '')
    )->toThrow(CannotUpdateLockedPropertyException::class);
});

it('blocks direct frontend modification of currentPath property', function () {
    expect(fn () => Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->set('currentPath', 'public/media/../../secret')
    )->toThrow(CannotUpdateLockedPropertyException::class);
});

// --- Authentication ---

it('blocks unauthenticated access on open', function () {
    auth()->logout();

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content')
        ->assertForbidden();
});

it('blocks unauthenticated upload', function () {
    auth()->logout();

    Livewire::test(MediaBrowserModal::class)
        ->call('uploadFile')
        ->assertForbidden();
});

it('blocks unauthenticated delete', function () {
    auth()->logout();

    Livewire::test(MediaBrowserModal::class)
        ->call('deleteFile', 'public/media/photo.jpg')
        ->assertForbidden();
});

// --- Security hardening ---

it('rejects sibling directories that share a name prefix with the root', function () {
    // Root is "public/media"; "public/media-private" must NOT be treated as inside root.
    Storage::disk('public')->makeDirectory('public/media-private');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('navigateToPath', 'public/media-private')
        ->assertSet('currentPath', 'public/media');
});

it('does not delete a file in a sibling prefixed directory', function () {
    Storage::disk('public')->put('public/media-private/secret.jpg', 'x');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->call('deleteFile', 'public/media-private/secret.jpg');

    expect(Storage::disk('public')->exists('public/media-private/secret.jpg'))->toBeTrue();
});

it('opens a listed private profile on another disk', function () {
    Storage::fake('local');
    config()->set([
        'filament-media-browser.profiles.documents' => [],
        'media-upload.profiles.documents' => [
            'disk' => 'local',
            'directory' => 'documents',
            'mimes' => ['text/plain'],
            'max_size' => 1024,
        ],
    ]);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file', profile: 'documents')
        ->assertSet('disk', 'local')
        ->assertSet('directory', 'documents');
});

it('enforces an authorization gate when configured', function () {
    config()->set('filament-media-browser.authorization', 'use-media-browser');
    Gate::define('use-media-browser', fn () => false);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->assertForbidden();
});

it('evaluates the Gate with the user from the configured guard', function () {
    config()->set('auth.guards.media', ['driver' => 'session', 'provider' => 'users']);
    config()->set('filament-media-browser.guard', 'media');
    config()->set('filament-media-browser.authorization', 'access-media');
    auth()->guard('media')->setUser((new User)->forceFill(['name' => 'Media operator']));
    Gate::define('access-media', fn (User $user): bool => $user->name === 'Media operator');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser')
        ->assertSet('isOpen', true);
});

// --- Type filter ---

it('exposes no filter options when mediaType is image', function () {
    $options = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->viewData('filterOptions');

    expect($options)->toBe([]);
});

it('exposes video/audio filter options when mediaType is media', function () {
    $options = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'media')
        ->viewData('filterOptions');

    expect($options)->toBe(['all', 'video', 'audio']);
});

it('exposes all category filter options when mediaType is file', function () {
    $options = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->viewData('filterOptions');

    expect($options)->toBe(['all', 'image', 'video', 'audio']);
});

it('rejects an invalid filter value and falls back to all', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->call('setFilter', 'bogus')
        ->assertSet('filter', 'all')
        ->call('setFilter', 'video')
        ->assertSet('filter', 'video');
});

it('narrows the file list by the active type filter', function () {
    Storage::disk('public')->put('public/media/pic.jpg', 'x');
    Storage::disk('public')->put('public/media/clip.mp4', 'x');
    Storage::disk('public')->put('public/media/song.mp3', 'x');

    $component = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file');

    expect($component->viewData('contents')['files'])->toHaveCount(3);

    $component->call('setFilter', 'image');
    $files = $component->viewData('contents')['files'];
    expect($files)->toHaveCount(1)
        ->and($files[0]['name'])->toBe('pic.jpg');

    $component->call('setFilter', 'audio');
    $files = $component->viewData('contents')['files'];
    expect($files)->toHaveCount(1)
        ->and($files[0]['name'])->toBe('song.mp3');
});

it('resets the filter to all when the browser is reopened', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->call('setFilter', 'video')
        ->assertSet('filter', 'video')
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'file')
        ->assertSet('filter', 'all');
});

it('requires an open authorized scope for storage operations', function () {
    Livewire::test(MediaBrowserModal::class)->call('uploadFile')->assertForbidden();
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser')
        ->call('closeBrowser')
        ->assertSet('disk', '')
        ->assertSet('directory', '')
        ->call('createFolder')
        ->assertForbidden();
});

it('checks the current media permission on subsequent renders', function () {
    config()->set('filament-media-browser.authorization', 'view-media');
    $allowed = true;
    Gate::define('view-media', function () use (&$allowed): bool {
        return $allowed;
    });

    $browser = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser')
        ->assertSet('isOpen', true);

    $allowed = false;
    $browser->set('search', 'photo')->assertForbidden();
});

it('allows browsing a read-only profile but denies mutation', function () {
    browserProfile('gallery', 'gallery', ['write_ability' => 'manage-gallery']);
    Gate::define('manage-gallery', fn () => false);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'gallery')
        ->assertSet('directory', 'public/gallery')
        ->set('newFolderName', 'Photos')
        ->call('createFolder')
        ->assertForbidden();
});

it('passes profile Gate context without interpreting it as an auth guard', function () {
    browserProfile('gallery', 'gallery', ['read_ability' => 'view-gallery']);

    Gate::before(function (User $user, string $ability, array $arguments): ?bool {
        return $ability === 'view-gallery' && is_string($arguments[0] ?? null) ? false : null;
    });
    Gate::define('view-gallery', fn (User $user, array $scope): bool => $scope === [
        'profile' => 'gallery',
        'disk' => 'public',
        'directory' => 'public/gallery',
    ]);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'gallery')
        ->assertSet('directory', 'public/gallery');
});

it('rejects profiles whose roots overlap on the same disk', function (string $first, string $second) {
    browserProfile('first', $first);
    browserProfile('second', $second);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'first')
        ->assertForbidden();
})->with([
    ['media/private', 'gallery'],
    ['gallery/events', 'gallery'],
    ['gallery', 'GALLERY/private'],
    ['gallery', 'gallery'],
]);

it('allows an explicit Gate policy on the default profile', function () {
    config()->set('filament-media-browser.profiles.filament-media-browser-public', ['read_ability' => 'view-default-media']);
    Gate::define('view-default-media', fn () => false);

    Livewire::test(MediaBrowserModal::class)->dispatch('open-media-browser')->assertForbidden();
});

it('uses a bounded folder listing', function () {
    config()->set('filament-media-browser.listing_limit', 2);
    foreach (['one.jpg', 'two.jpg', 'three.jpg'] as $name) {
        Storage::disk('public')->put('public/media/'.$name, 'fixture');
    }

    $contents = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser')
        ->viewData('contents');

    expect($contents['files'])->toHaveCount(2)
        ->and($contents['truncated'])->toBeTrue();
});

it('stores a stable private media reference separately from its preview URL', function () {
    config()->set('filament-media-browser.preview_modes', ['public' => 'temporary']);
    Storage::disk('public')->buildTemporaryUrlsUsing(fn ($path) => 'https://preview.example.test/'.rawurlencode($path));
    Storage::disk('public')->put('public/media/private.jpg', 'fixture');

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', storeReference: true)
        ->call('selectFile', 'public/media/private.jpg')
        ->assertDispatched('media-selected', fn (string $event, array $params) => $params['url'] === 'media://public/public/media/private.jpg')
        ->assertDispatched('media-preview-resolved', fn (string $event, array $params) => str_starts_with($params['preview'], 'https://preview.example.test/'))
        ->assertSet('isOpen', false);
});
