<?php

declare(strict_types=1);

use CodePulse2020\FilamentMediaBrowser\Forms\Components\MediaPicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\Livewire;

final class MediaPickerTestHost extends Component implements HasForms
{
    use InteractsWithForms;

    public array $data = [];

    public function mount(): void
    {
        $this->form->fill(['photo' => 'media://public/public/media/cover.jpg']);
    }

    public function form($form)
    {
        return $form->schema([MediaPicker::make('photo')->storeReference()])->statePath('data');
    }

    public function render()
    {
        return view('media-picker-test::media-picker-host');
    }
}

it('renders the media picker in a Filament form with the package panel hook', function () {
    view()->addNamespace('media-picker-test', __DIR__.'/fixtures');
    Storage::fake('public')->buildTemporaryUrlsUsing(fn () => 'https://preview.example.test/cover.jpg');
    config()->set('filament-media-browser.preview_modes', ['public' => 'temporary']);
    $this->actingAs(new User);

    Livewire::test(MediaPickerTestHost::class)
        ->assertSee('preview.example.test', escape: false)
        ->assertSee('open-media-browser')
        ->assertSee('storeReference')
        ->assertSeeHtml('data-filament-media-browser');
});
