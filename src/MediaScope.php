<?php

declare(strict_types=1);

namespace CodePulse2020\FilamentMediaBrowser;

use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

final class MediaScope
{
    private static function user(): Authenticatable
    {
        $panel = Filament::getCurrentPanel();
        $guard = config('filament-media-browser.guard') ?? $panel?->getAuthGuard() ?? config('filament.auth.guard');
        $user = auth($guard)->user();

        abort_unless($user !== null, 403);
        abort_if($panel !== null && $user instanceof FilamentUser && ! $user->canAccessPanel($panel), 403);

        $ability = config('filament-media-browser.authorization');
        abort_if(is_string($ability) && $ability !== '' && Gate::forUser($user)->denies($ability), 403);

        return $user;
    }

    /**
     * Resolves a browser profile to its media-upload location.
     *
     * @return array{string, string, string} profile name, disk and root directory
     */
    public static function resolve(?string $profile, string $operation = 'read'): array
    {
        $user = self::user();
        $profile ??= self::defaultProfile();
        $profiles = self::profiles();

        abort_unless(array_key_exists($profile, $profiles), 403);
        [$disk, $root] = $profiles[$profile];

        $policy = config('filament-media-browser.profiles.'.$profile);
        $policy = is_array($policy) ? $policy : [];
        $abilities = [$policy['ability'] ?? null, $policy['read_ability'] ?? null];
        if ($operation === 'write') {
            $abilities[] = $policy['write_ability'] ?? null;
        }
        $context = ['profile' => $profile, 'disk' => $disk, 'directory' => $root];
        foreach (array_unique($abilities, SORT_REGULAR) as $ability) {
            abort_if(is_string($ability) && $ability !== '' && Gate::forUser($user)->denies($ability, [$context]), 403);
        }

        return [$profile, $disk, $root];
    }

    public static function defaultProfile(): string
    {
        $profile = config('filament-media-browser.profile', FilamentMediaBrowserServiceProvider::DEFAULT_UPLOAD_PROFILE);

        return is_string($profile) && trim($profile) !== '' ? $profile : FilamentMediaBrowserServiceProvider::DEFAULT_UPLOAD_PROFILE;
    }

    /**
     * The default profile plus every profile listed in the browser config.
     *
     * @return list<string>
     */
    public static function profileNames(): array
    {
        $names = [self::defaultProfile()];
        foreach (array_keys((array) config('filament-media-browser.profiles', [])) as $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Allowed profiles and their locations. Roots of different profiles on the
     * same disk may not overlap, so one profile's Gate cannot be bypassed by
     * browsing another profile's root.
     *
     * @return array<string, array{string, string}>
     */
    private static function profiles(): array
    {
        $disks = config('filesystems.disks', []);
        $located = [];

        foreach (self::profileNames() as $name) {
            $location = MediaProfile::location($name);
            abort_if($location === null || ! isset($disks[$location[0]]), 403);

            [$disk, $root] = $location;
            $caseInsensitive = ($disks[$disk]['driver'] ?? null) === 'local';
            $candidate = $caseInsensitive ? mb_strtolower($root, 'UTF-8') : $root;
            foreach ($located as [$otherDisk, $otherRoot]) {
                $otherRoot = $caseInsensitive ? mb_strtolower($otherRoot, 'UTF-8') : $otherRoot;
                abort_if($otherDisk === $disk && (self::contains($otherRoot, $candidate) || self::contains($candidate, $otherRoot)), 403);
            }

            $located[$name] = [$disk, $root];
        }

        return $located;
    }

    public static function normalize(string $path): ?string
    {
        if (str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/\A[A-Za-z]:|\p{C}/u', $path) !== 0) {
            return null;
        }

        $segments = explode('/', $path);
        if (in_array('..', $segments, true)) {
            return null;
        }

        $normalized = implode('/', array_filter($segments, fn (string $segment): bool => $segment !== '' && $segment !== '.'));

        return $normalized === '' ? null : $normalized;
    }

    public static function contains(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, $root.'/');
    }
}
