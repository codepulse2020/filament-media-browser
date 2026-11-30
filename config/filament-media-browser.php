<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Profiles
    |--------------------------------------------------------------------------
    |
    | Where files live is defined only by media-upload profiles
    | (config/media-upload.php). The browser opens a profile's disk at its
    | effective directory, and uploads are stored by that profile, e.g.
    | public/media/{year}/{month}/{ulid}.jpg.
    |
    | profile  => the profile used when a picker does not call ->profile().
    | profiles => every other profile a picker may open (a security
    |             whitelist: the frontend can only name these). Optional Gate
    |             abilities restrict the whole profile, or reads and writes
    |             independently. Roots of profiles on the same disk may not
    |             overlap.
    |
    */
    'profile' => 'filament-media-browser-public',

    'profiles' => [
        // 'hero-images' => ['ability' => 'manage-heroes'],
        // 'private-documents' => ['read_ability' => 'view-documents', 'write_ability' => 'manage-documents'],
    ],

    // Cap the entries scanned per folder. Search applies to this window.
    'listing_limit' => 100,
    'selection_limit' => 50,

    // Override empty-folder creation capability for individual disks.
    'empty_folders' => [],

    // For each disk, choose public, temporary, or disabled. Disks configured
    // with public visibility default to public; others default to temporary.
    'preview_modes' => [],
    'preview_ttl' => 5,

    // Optional invokable class configured by the host for authorized preview URLs.
    'preview_url_resolver' => null,

    /*
    |--------------------------------------------------------------------------
    | Authorization (Security)
    |--------------------------------------------------------------------------
    |
    | guard         => the auth guard used to gate the browser. null resolves to
    |                  the current Filament panel guard, or the app guard.
    | authorization => an optional Gate ability name. When set, the current user
    |                  must pass Gate::allows($ability) to use the browser.
    |
    */
    'guard' => null,

    'authorization' => null,

    /*
    |--------------------------------------------------------------------------
    | Output Format
    |--------------------------------------------------------------------------
    |
    | When true, selected files store the full URL via Storage::url().
    | When false, selected files store the relative path (e.g. "public/media/photo.jpg").
    | This can be overridden per field via ->storeAsUrl() or ->storePath().
    |
    */
    'store_as_url' => true,

];
