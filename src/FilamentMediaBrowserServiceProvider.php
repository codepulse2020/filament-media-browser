<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser;

use CodePulse2020\FilamentMediaBrowser\Livewire\MediaBrowserModal;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class FilamentMediaBrowserServiceProvider extends PackageServiceProvider
{
    public static string $name = 'filament-media-browser';

    public const DEFAULT_UPLOAD_PROFILE = 'filament-media-browser-public';

    /** Livewire's own default for temporary uploads when its rules are not configured. */
    private const LIVEWIRE_DEFAULT_MAX_KB = 12288;

    public function configurePackage(Package $package): void
    {
        $package
            ->name(static::$name)
            ->hasConfigFile()
            ->hasViews()
            ->hasTranslations();
    }

    public function packageBooted(): void
    {
        $profile = 'media-upload.profiles.'.self::DEFAULT_UPLOAD_PROFILE;
        if (! config()->has($profile)) {
            config()->set($profile, [
                'disk' => 'public',
                'directory' => 'media',
                'visibility' => 'public',
                'mimes' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
                'max_size' => 10 * 1024,
            ]);
        }

        $this->syncLivewireUploadLimit();

        Livewire::component('filament-media-browser', MediaBrowserModal::class);

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => Blade::render('@livewire(\'filament-media-browser\')'),
        );
    }

    /**
     * Livewire receives every file before media-upload sees it. Unless the host
     * configured Livewire's temporary upload rules itself, raise its size limit
     * to the largest profile used by the browser, so the profile stays the only
     * place that decides how large an upload may be.
     */
    protected function syncLivewireUploadLimit(): void
    {
        if (config('livewire.temporary_file_upload.rules') !== null) {
            return;
        }

        $max = self::LIVEWIRE_DEFAULT_MAX_KB;
        foreach (MediaScope::profileNames() as $name) {
            // An invalid profile cannot be opened, so it cannot widen the limit.
            $max = max($max, MediaProfile::rules($name)?->maxSizeKb ?? 0);
        }

        if ($max > self::LIVEWIRE_DEFAULT_MAX_KB) {
            config()->set('livewire.temporary_file_upload.rules', ['required', 'file', 'max:'.$max]);
        }
    }
}
