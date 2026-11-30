<?php

declare(strict_types=1);

use CodePulse2020\FilamentMediaBrowser\Livewire\MediaBrowserModal;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/** Local listings never return a cursor; this renders the paginated folder buttons without S3. */
class PaginatedMediaBrowserModal extends MediaBrowserModal
{
    protected function listing($storage, string $path, ?string $cursor = null): array
    {
        return ['next' => 'next-page'] + parent::listing($storage, $path, $cursor);
    }
}

/**
 * The strings passed to a Livewire action by every rendered wire:click attribute calling it.
 *
 * @return array<int, string>
 */
function wireClickArguments(string $html, string $action): array
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8">'.$html);
    $arguments = [];

    foreach ((new DOMXPath($document))->query('//@*[starts-with(name(), "wire:click")]') as $attribute) {
        if (! str_starts_with($attribute->value, $action.'(')) {
            continue;
        }

        // A single quoted literal with no bare quote inside cannot end early and run as an expression.
        expect($attribute->value)->toMatch('/^'.$action.'\(\'(?:[^\'"\\\\]|\\\\.)*\'\)$/u');

        $arguments[] = json_decode('"'.substr($attribute->value, strlen($action) + 2, -2).'"', flags: JSON_THROW_ON_ERROR);
    }

    return $arguments;
}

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

dataset('awkward names', [
    'quotes, Chinese and brackets' => ['照片 "最終版" (1) \'備份\' [2]'],
    'expression injection' => ['a\'); $wire.closeBrowser(); (\'b'],
    'markup and Blade syntax' => ['<b> & @js($x) {{ 1 }}'],
]);

it('serializes names as JavaScript strings in every wire:click action', function (string $name) {
    $file = 'public/media/'.$name.'.jpg';
    $folder = 'public/media/'.$name;
    Storage::disk('public')->put($file, 'fake');
    Storage::disk('public')->makeDirectory($folder);

    $html = Livewire::test(PaginatedMediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->html();

    expect(wireClickArguments($html, 'selectFile'))->toBe([$file])
        ->and(wireClickArguments($html, 'deleteFile'))->toBe([$file])
        ->and(wireClickArguments($html, 'navigateToFolder'))->toBe([$name])
        ->and(wireClickArguments($html, 'navigateToPath'))->toContain($folder)
        ->and(wireClickArguments($html, 'toggleFolder'))->toBe([$folder])
        ->and(wireClickArguments($html, 'deleteFolderByPath'))->toBe([$folder]);
})->with('awkward names');

it('leaves no uncompiled Blade directive in the rendered browser', function () {
    Storage::disk('public')->put('public/media/photo.jpg', 'fake');
    Storage::disk('public')->makeDirectory('public/media/photos');

    Livewire::test(PaginatedMediaBrowserModal::class)
        ->dispatch('open-media-browser', statePath: 'data.content', mediaType: 'image')
        ->assertDontSeeHtml('@js(');
});
