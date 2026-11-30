<?php

declare(strict_types=1);

use CodePulse2020\FilamentMediaBrowser\FilamentMediaBrowserServiceProvider;
use CodePulse2020\FilamentMediaBrowser\Forms\Components\MediaPicker;
use CodePulse2020\FilamentMediaBrowser\Livewire\MediaBrowserModal;
use CodePulse2020\FilamentMediaBrowser\MediaProfile;
use CodePulse2020\MediaUpload\MediaUploader;
use CodePulse2020\MediaUpload\UploadContext;
use CodePulse2020\MediaUpload\UploadRules;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    Storage::disk('local')->makeDirectory('uploads/browser/inbox');
    $this->actingAs(new User);

    config()->set([
        'filament-media-browser.profiles' => ['browser' => []],
        'media-upload.profiles.browser' => [
            'disk' => 'local',
            'directory' => 'uploads/browser',
            'mimes' => ['image/jpeg'],
            'max_size' => 512,
        ],
    ]);
});

function browserWithUploadProfile(): mixed
{
    return Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', profile: 'browser', storeReference: true)
        ->call('navigateToFolder', 'inbox');
}

function profileFolder(string $folder = 'inbox'): string
{
    $date = date(app(MediaUploader::class)->rules('browser')->dateDirectory);

    return trim('uploads/browser/'.$folder, '/').'/'.$date;
}

it('stores uploads in the open folder under the profile date folder and shows that folder', function () {
    $browser = browserWithUploadProfile()
        ->set('upload', [UploadedFile::fake()->image('photo.jpg')])
        ->assertHasNoErrors();

    $files = Storage::disk('local')->allFiles('uploads/browser');
    expect($files)->toHaveCount(1)
        ->and(dirname($files[0]))->toBe(profileFolder())
        ->and(basename($files[0]))->toMatch('/^[0-9a-z]{26}\.jpg$/');

    $browser->assertSet('currentPath', profileFolder())
        ->assertSee(basename($files[0]));
});

it('does not write a file rejected by the media-upload profile', function () {
    browserWithUploadProfile()
        ->set('upload', [UploadedFile::fake()->image('photo.png')])
        ->assertHasErrors(['upload']);

    expect(Storage::disk('local')->allFiles('uploads'))->toBeEmpty();
});

it('explains each rejection using the media-upload profile rules', function () {
    $browser = browserWithUploadProfile()
        ->set('upload', [
            UploadedFile::fake()->image('photo.png'),
            UploadedFile::fake()->image('large.jpg')->size(600),
            UploadedFile::fake()->image('ok.jpg'),
        ]);

    $errors = $browser->errors()->get('upload');
    expect($errors)->toBe([
        'photo.png: this file type is not accepted (allowed: '.strtoupper(implode(', ', array_unique(app(MediaUploader::class)->rules('browser')->extensions))).').',
        'large.jpg: the file exceeds the 512 KB limit.',
    ])->and(Storage::disk('local')->allFiles(profileFolder()))->toHaveCount(1);
});

it('limits the file picker to the types the profile accepts', function () {
    browserWithUploadProfile()->assertSeeHtml('accept="image/jpeg"');
});

it('raises the Livewire temporary upload limit to the largest browser profile', function () {
    config()->set('media-upload.profiles.browser.max_size', 50 * 1024);

    (fn () => $this->syncLivewireUploadLimit())->call(new FilamentMediaBrowserServiceProvider(app()));

    expect(config('livewire.temporary_file_upload.rules'))->toBe(['required', 'file', 'max:51200']);
});

it('keeps Livewire temporary upload rules configured by the host', function () {
    config()->set('media-upload.profiles.browser.max_size', 50 * 1024);
    config()->set('livewire.temporary_file_upload.rules', ['required', 'file', 'max:2048']);

    (fn () => $this->syncLivewireUploadLimit())->call(new FilamentMediaBrowserServiceProvider(app()));

    expect(config('livewire.temporary_file_upload.rules'))->toBe(['required', 'file', 'max:2048']);
});

it('accepts private documents allowed by the configured media-upload profile', function () {
    config()->set('media-upload.profiles.browser.mimes', ['text/plain']);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', mediaType: 'file', profile: 'browser', storeReference: true)
        ->set('upload', [UploadedFile::fake()->createWithContent('notes.txt', 'A plain text test fixture.')])
        ->assertHasNoErrors();

    $files = Storage::disk('local')->allFiles('uploads/browser');
    expect($files)->toHaveCount(1)
        ->and(Storage::disk('local')->get($files[0]))->toBe('A plain text test fixture.');
});

it('rejects a hook that moves a file outside the profile directory', function () {
    config()->set('media-upload.profiles.browser.hooks.before_store', [
        function (UploadContext $context, Closure $next): UploadContext {
            $result = $next($context);
            $context->directory = 'uploads/elsewhere';

            return $result;
        },
    ]);

    browserWithUploadProfile()
        ->set('upload', [UploadedFile::fake()->image('photo.jpg')])
        ->assertHasErrors(['upload']);

    expect(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('processes uploads in the effective public profile directory', function () {
    config()->set([
        'media-upload.profiles.browser.disk' => 'public',
        'media-upload.profiles.browser.directory' => 'gallery',
        'media-upload.profiles.browser.visibility' => 'public',
    ]);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', profile: 'browser')
        ->assertSet('directory', 'public/gallery')
        ->set('upload', [UploadedFile::fake()->image('photo.jpg')])
        ->assertHasNoErrors();

    $files = Storage::disk('public')->allFiles();
    expect($files)->toHaveCount(1)
        ->and(dirname($files[0]))->toBe('public/gallery/'.date('Y/m'));
});

it('still requires browser write permission before starting the delegated upload', function () {
    config()->set('filament-media-browser.profiles.browser.write_ability', 'manage-media');
    Gate::define('manage-media', fn () => false);

    browserWithUploadProfile()
        ->call('_startUpload', 'upload', [], true)
        ->assertForbidden();

    expect(Storage::disk('local')->allFiles())->toBeEmpty();
});

it('only opens profiles listed in the browser config', function () {
    config()->set('media-upload.profiles.secret', [
        'disk' => 'local',
        'directory' => 'secret',
        'mimes' => ['image/jpeg'],
        'max_size' => 512,
    ]);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'secret')
        ->assertForbidden();
});

it('opens the profile requested by the TinyMCE field', function (?string $disk, ?string $directory) {
    // Keep in sync with the event payload in filament-forms-tinymce.
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', profile: 'browser', disk: $disk, directory: $directory, storeAsUrl: true)
        ->assertSet('isOpen', true)
        ->assertSet('profile', 'browser')
        ->assertSet('disk', 'local')
        ->assertSet('directory', 'uploads/browser');
})->with([
    'profile only' => [null, null],
    'with parameters for 1.x' => ['public', 'elsewhere'],
]);

it('opens the default profile for a TinyMCE field without a media location', function () {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', profile: null, disk: null, directory: null, storeAsUrl: true)
        ->assertSet('profile', FilamentMediaBrowserServiceProvider::DEFAULT_UPLOAD_PROFILE);
});

it('refuses removed location parameters instead of opening another location', function (?string $disk, ?string $directory) {
    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image', profile: null, disk: $disk, directory: $directory, storeAsUrl: true)
        ->assertForbidden();
})->with([
    'disk' => ['s3', null],
    'directory' => [null, 'uploads/articles'],
]);

it('refuses profiles whose roots overlap on the same disk', function () {
    config()->set([
        'filament-media-browser.profiles.nested' => [],
        'media-upload.profiles.nested' => [
            'disk' => 'local',
            'directory' => 'uploads/browser/nested',
            'mimes' => ['image/jpeg'],
            'max_size' => 512,
        ],
    ]);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'browser')
        ->assertForbidden();
});

it('does not store a file the profile accepts but the browser media type would hide', function () {
    config()->set('media-upload.profiles.browser.mimes', ['image/jpeg', 'text/plain']);

    $browser = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', mediaType: 'image', profile: 'browser')
        ->assertSeeHtml('accept="image/jpeg"')
        ->set('upload', [UploadedFile::fake()->createWithContent('notes.txt', 'A plain text test fixture.')]);

    expect($browser->errors()->get('upload'))->toHaveCount(1)
        ->and($browser->errors()->first('upload'))->toStartWith('notes.txt: this file type is not accepted (allowed: JP')
        ->and(Storage::disk('local')->allFiles('uploads'))->toBeEmpty();
});

it('hides the upload button when the profile accepts none of the media type', function () {
    config()->set('media-upload.profiles.browser.mimes', ['text/plain']);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', mediaType: 'image', profile: 'browser')
        ->assertDontSeeHtml('x-ref="fileUpload"');
});

it('derives the media type from the profile when none is given', function (array $mimes, string $type) {
    config()->set('media-upload.mime_map', config('media-upload.mime_map') + ['video/mp4' => ['mp4'], 'audio/mpeg' => ['mp3']]);
    config()->set('media-upload.profiles.browser.mimes', $mimes);

    Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', profile: 'browser')
        ->assertSet('mediaType', $type);

    expect(MediaPicker::make('attachment')->profile('browser')->getMediaType())->toBe($type);
})->with([
    'images' => [['image/jpeg'], 'image'],
    'video and audio' => [['video/mp4', 'audio/mpeg'], 'media'],
    'mixed' => [['image/jpeg', 'text/plain'], 'file'],
]);

it('uploads into the folder holding a date folder instead of nesting date folders', function () {
    Storage::disk('local')->makeDirectory('uploads/browser/inbox/2020/01');

    browserWithUploadProfile()
        ->call('navigateToPath', 'uploads/browser/inbox/2020/01')
        ->set('upload', [UploadedFile::fake()->image('photo.jpg')])
        ->assertHasNoErrors()
        ->assertSet('currentPath', profileFolder());

    expect(Storage::disk('local')->allFiles('uploads/browser'))->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles(profileFolder()))->toHaveCount(1);
});

it('stores directly in the open folder when the profile has no date folder', function () {
    config()->set('media-upload.profiles.browser.date_directory', null);

    browserWithUploadProfile()
        ->set('upload', [UploadedFile::fake()->image('photo.jpg')])
        ->assertHasNoErrors()
        ->assertSet('currentPath', 'uploads/browser/inbox');

    expect(Storage::disk('local')->files('uploads/browser/inbox'))->toHaveCount(1);
});

it('explains that a folder media-upload refuses cannot take uploads', function () {
    Storage::disk('local')->makeDirectory('uploads/browser/my files');

    $browser = Livewire::test(MediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', profile: 'browser')
        ->call('navigateToPath', 'uploads/browser/my files')
        ->set('upload', [UploadedFile::fake()->image('photo.jpg')]);

    expect($browser->errors()->get('upload'))->toBe([
        'photo.jpg: '.__('filament-media-browser::messages.upload_reason.invalid_directory'),
    ])->and(Storage::disk('local')->allFiles('uploads/browser'))->toBeEmpty();
});

it('deletes files through media-upload', function () {
    Storage::disk('local')->put('uploads/browser/inbox/photo.jpg', 'x');

    browserWithUploadProfile()
        ->call('deleteFile', 'uploads/browser/inbox/photo.jpg')
        ->assertHasNoErrors();

    expect(Storage::disk('local')->exists('uploads/browser/inbox/photo.jpg'))->toBeFalse();
});

it('keeps content-addressed files that media-upload considers shared', function () {
    config()->set('media-upload.filename.generator', 'hash');
    $path = 'uploads/browser/inbox/'.hash('sha256', 'x').'.jpg';
    Storage::disk('local')->put($path, 'x');

    browserWithUploadProfile()
        ->call('deleteFile', $path)
        ->assertHasErrors(['media']);

    expect(Storage::disk('local')->exists($path))->toBeTrue();
});

it('strips trailing date folders from the upload sub directory', function (?string $format, string $folder, string $expected) {
    $rules = new UploadRules('p', [], [], 1, null, null, 'private', 'inline', false, 'local', 'root', $format);

    expect(MediaProfile::subdirectoryFor($rules, 'root', $folder))->toBe($expected);
})->with([
    'profile root' => ['Y/m', 'root', ''],
    'date folder' => ['Y/m', 'root/2026/11', ''],
    'nested date folder' => ['Y/m', 'root/a/b/2026/11', 'a/b'],
    'year only' => ['Y/m', 'root/a/2026', 'a/2026'],
    'dashed format' => ['Y-m', 'root/a/2026-11', 'a'],
    'no date folder' => [null, 'root/a/2026/11', 'a/2026/11'],
]);
