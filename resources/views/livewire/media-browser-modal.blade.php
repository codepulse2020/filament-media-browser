<div data-filament-media-browser>
    @if($isOpen)
        <div
            class="fixed inset-0 flex items-center justify-center bg-gray-950/60 p-4 backdrop-blur-sm"
            style="z-index: 1500"
            x-data
            x-on:keydown.escape.window="$wire.closeBrowser()"
        >
            <div class="flex w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10" style="height: 85vh">

                {{-- Header --}}
                <div class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-3.5 dark:border-gray-700">
                    <div class="flex items-center gap-3">
                        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 001.5-1.5V6a1.5 1.5 0 00-1.5-1.5H3.75A1.5 1.5 0 002.25 6v12a1.5 1.5 0 001.5 1.5zm10.5-11.25h.008v.008h-.008V8.25zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z"/>
                            </svg>
                        </div>
                        <div class="flex flex-col">
                            <h2 class="text-base font-semibold leading-5 text-gray-950 dark:text-white">
                                {{ __('filament-media-browser::messages.media_browser') }}
                            </h2>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ __('filament-media-browser::messages.subtitle') }}
                            </p>
                        </div>
                    </div>
                    <x-filament::icon-button
                        icon="heroicon-o-x-mark"
                        color="gray"
                        :label="__('filament-media-browser::messages.close')"
                        wire:click="closeBrowser"
                    />
                </div>

                {{-- Toolbar --}}
                <div class="flex items-center gap-3 border-b border-gray-200 px-5 py-2.5 dark:border-gray-700">
                    <div class="w-full max-w-xs">
                        <x-filament::input.wrapper>
                            <input
                                type="text"
                                wire:model.live.debounce.300ms="search"
                                placeholder="{{ __('filament-media-browser::messages.search') }}"
                                class="block w-full border-none bg-transparent px-3 py-1.5 text-base text-gray-950 outline-none transition duration-75 placeholder:text-gray-400 focus:ring-0 dark:text-white dark:placeholder:text-gray-500 sm:text-sm sm:leading-6"
                            />
                        </x-filament::input.wrapper>
                    </div>

                    {{-- Right cluster: type filter + actions, pinned to the right --}}
                    <div class="ms-auto flex items-center gap-3">

                    {{-- Type filter (only when the field allows more than one category) --}}
                    @if(!empty($filterOptions))
                        <div class="flex items-center gap-0.5 rounded-lg border border-gray-200 bg-gray-100 p-0.5 dark:border-gray-700 dark:bg-gray-800">
                            @foreach($filterOptions as $option)
                                <button
                                    type="button"
                                    wire:click="setFilter('{{ $option }}')"
                                    class="rounded-md px-3 py-1 text-xs font-medium transition duration-75
                                        {{ $filter === $option
                                            ? 'bg-white text-gray-950 shadow-sm dark:bg-gray-700 dark:text-white'
                                            : 'text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200' }}"
                                >
                                    {{ __('filament-media-browser::messages.filter_' . $option) }}
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div class="flex items-center gap-2">
                        @if($canWrite && $supportsEmptyFolders)
                        {{-- New Folder --}}
                        <div x-data="{ showInput: false }" class="flex items-center gap-2">
                            <template x-if="showInput">
                                <div class="flex items-center gap-2">
                                    <x-filament::input.wrapper>
                                        <input
                                            type="text"
                                            wire:model="newFolderName"
                                            placeholder="{{ __('filament-media-browser::messages.folder_name') }}"
                                            x-on:keydown.enter="$wire.createFolder(); showInput = false"
                                            x-on:keydown.escape="showInput = false"
                                            class="block w-32 border-none bg-transparent px-3 py-1.5 text-base text-gray-950 outline-none transition duration-75 placeholder:text-gray-400 focus:ring-0 dark:text-white dark:placeholder:text-gray-500 sm:text-sm sm:leading-6"
                                        />
                                    </x-filament::input.wrapper>
                                    <x-filament::icon-button
                                        icon="heroicon-o-check"
                                        color="success"
                                        size="sm"
                                        :label="__('filament-media-browser::messages.create')"
                                        wire:click="createFolder"
                                        x-on:click="showInput = false"
                                    />
                                </div>
                            </template>
                            <x-filament::button
                                icon="heroicon-o-folder-plus"
                                color="gray"
                                size="sm"
                                outlined
                                x-on:click="showInput = !showInput"
                            >
                                {{ __('filament-media-browser::messages.new_folder') }}
                            </x-filament::button>
                        </div>

                        @endif
                        @if($canWrite && $uploadAccept !== '')
                        {{-- Upload: only types both the profile and this browser's media type accept --}}
                        <div x-data="{ uploading: false }" x-on:livewire-upload-start="uploading = true" x-on:livewire-upload-finish="uploading = false" x-on:livewire-upload-error="uploading = false">
                            <x-filament::button
                                icon="heroicon-o-arrow-up-tray"
                                size="sm"
                                x-on:click="$refs.fileUpload.click()"
                                x-bind:disabled="uploading"
                            >
                                <span x-show="!uploading">{{ __('filament-media-browser::messages.upload') }}</span>
                                <span x-show="uploading" x-cloak class="flex items-center gap-1">
                                    <x-filament::loading-indicator class="h-4 w-4" />
                                    {{ __('filament-media-browser::messages.uploading') }}
                                </span>
                            </x-filament::button>
                            <input
                                type="file"
                                multiple
                                accept="{{ $uploadAccept }}"
                                x-ref="fileUpload"
                                wire:model="upload"
                                class="hidden"
                            />
                        </div>
                        @endif
                    </div>
                    </div>
                </div>

                {{-- Body: Dual Panel --}}
                <div class="flex flex-1 overflow-hidden">

                    {{-- Sidebar (Folder Tree) --}}
                    <nav class="w-56 shrink-0 overflow-y-auto border-r border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900">
                        <div class="mb-2 flex items-center justify-between px-1.5">
                            <span class="text-[11px] font-bold uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ __('filament-media-browser::messages.folders') }}</span>
                            <span class="flex h-4 min-w-4 items-center justify-center rounded-full bg-gray-200 px-1 text-[10px] font-semibold text-gray-500 dark:bg-gray-700 dark:text-gray-400">{{ $folderCount }}</span>
                        </div>
                        <div x-data="{ expanded: true }">
                            {{-- Root folder --}}
                            <div class="flex items-center">
                                @if(!empty($folderTree))
                                    <button
                                        type="button"
                                        x-on:click.stop="expanded = !expanded"
                                        class="flex h-5 w-5 shrink-0 items-center justify-center rounded text-gray-400 transition duration-75 hover:text-gray-600 dark:hover:text-gray-300"
                                    >
                                        <svg
                                            class="h-3 w-3 transition duration-75"
                                            x-bind:class="expanded ? 'rotate-90' : ''"
                                            fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                        >
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                                        </svg>
                                    </button>
                                @else
                                    <span class="w-5 shrink-0"></span>
                                @endif

                                <button
                                    type="button"
                                    wire:click="navigateToPath(@js($directory))"
                                    x-on:click="if (!expanded) expanded = true"
                                    class="flex min-w-0 flex-1 items-center gap-1.5 rounded-lg px-1.5 py-1 text-sm transition duration-75
                                        {{ $currentPath === $directory
                                            ? 'bg-primary-50 font-medium text-primary-600 dark:bg-primary-500/10 dark:text-primary-400'
                                            : 'text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800' }}"
                                >
                                    <svg x-show="expanded" class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M5 19a2 2 0 01-2-2V7a2 2 0 012-2h4l2 2h4a2 2 0 012 2v1M5 19h14a2 2 0 002-2v-5a2 2 0 00-2-2H9a2 2 0 00-2 2v5a2 2 0 01-2 2z"/>
                                    </svg>
                                    <svg x-show="!expanded" x-cloak class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"/>
                                    </svg>
                                    <span class="truncate">{{ basename($directory) }}</span>
                                </button>
                            </div>

                            {{-- Nested folders --}}
                            @if(!empty($folderTree))
                                <div x-show="expanded" x-cloak class="ps-5 mt-0.5">
                                    @include('filament-media-browser::livewire.partials.folder-tree-items', ['items' => $folderTree])
                                </div>
                            @endif
                        </div>
                    </nav>

                    {{-- Main Panel --}}
                    <div class="flex flex-1 flex-col overflow-hidden">

                        {{-- Breadcrumb --}}
                        <div class="flex items-center gap-1 overflow-x-auto border-b border-gray-200 px-5 py-2 dark:border-gray-700">
                            @foreach($breadcrumbs as $index => $crumb)
                                @php $is_last = $index === count($breadcrumbs) - 1; @endphp
                                @if($index > 0)
                                    <svg class="h-3.5 w-3.5 shrink-0 text-gray-300 dark:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                                    </svg>
                                @endif
                                <button
                                    type="button"
                                    @unless($is_last) wire:click="navigateToBreadcrumb({{ $index }})" @endunless
                                    @disabled($is_last)
                                    class="shrink-0 rounded-md px-1.5 py-0.5 text-xs transition duration-75
                                        {{ $is_last
                                            ? 'font-semibold text-gray-950 dark:text-white'
                                            : 'font-medium text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-200' }}"
                                >
                                    {{ $crumb }}
                                </button>
                            @endforeach
                        </div>

                        {{-- Content Grid --}}
                        <div class="flex-1 overflow-y-auto p-4">
                            @error('media')
                                <p role="alert" class="mb-3 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                            @enderror
                            @foreach($errors->get('upload') as $message)
                                <p role="alert" class="mb-3 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                            @endforeach
                            @error('upload.*')
                                <p role="alert" class="mb-3 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                            @enderror
                            @if($contents['truncated'] && ! $contents['hasNext'])
                                <p role="status" class="mb-3 text-sm text-gray-500">{{ __('filament-media-browser::messages.listing_limit_reached') }}</p>
                            @endif
                            @if($listingCursor !== null || $contents['hasNext'])
                                <div class="mb-3 flex flex-wrap gap-2">
                                    <x-filament::button size="sm" color="gray" wire:click="firstListingPage" :disabled="$listingCursor === null">
                                        {{ __('filament-media-browser::messages.first_page') }}
                                    </x-filament::button>
                                    <x-filament::button size="sm" color="gray" wire:click="nextListingPage" :disabled="! $contents['hasNext']">
                                        {{ __('filament-media-browser::messages.next_page') }}
                                    </x-filament::button>
                                </div>
                                @if($contents['folders'] !== [])
                                    <div class="mb-3 flex flex-wrap gap-2">
                                        @foreach($contents['folders'] as $folder)
                                            <x-filament::button size="sm" color="gray" icon="heroicon-o-folder" wire:click="navigateToFolder({{ \Illuminate\Support\Js::from($folder) }})">
                                                {{ $folder }}
                                            </x-filament::button>
                                        @endforeach
                                    </div>
                                @endif
                            @endif
                            @php
                                $has_files = !empty($contents['files']);
                            @endphp

                            @if($has_files)
                                <div class="grid grid-cols-3 gap-3 sm:grid-cols-4 lg:grid-cols-5">
                                    @foreach($contents['files'] as $file)
                                        @php
                                            $is_selected = in_array($file['path'], $selectedFiles, true);
                                        @endphp
                                        <div
                                            wire:key="file-{{ md5($file['path']) }}"
                                            class="group relative flex cursor-pointer flex-col overflow-hidden rounded-xl border transition duration-75 {{ $is_selected ? 'border-primary-500 ring-2 ring-primary-500/30' : 'border-gray-200 hover:border-primary-400 dark:border-gray-700 dark:hover:border-primary-500' }}"
                                            wire:click="selectFile(@js($file['path']))"
                                        >
                                            <div class="relative aspect-square bg-gray-100 dark:bg-gray-800">
                                                @if($file['url'] && str_starts_with($file['mime'], 'image/'))
                                                    <img
                                                        src="{{ $file['url'] }}"
                                                        alt="{{ $file['name'] }}"
                                                        class="h-full w-full object-cover"
                                                        loading="lazy"
                                                    />
                                                @elseif(str_starts_with($file['mime'], 'video/'))
                                                    <div class="flex h-full w-full items-center justify-center">
                                                        <div class="flex h-11 w-11 items-center justify-center rounded-full bg-purple-500/15 text-purple-500">
                                                            <svg class="h-5 w-5" fill="currentColor" viewBox="0 0 24 24">
                                                                <path d="M8 5v14l11-7z"/>
                                                            </svg>
                                                        </div>
                                                    </div>
                                                @elseif(str_starts_with($file['mime'], 'audio/'))
                                                    <div class="flex h-full w-full items-center justify-center">
                                                        <div class="flex h-11 w-11 items-center justify-center rounded-full bg-amber-500/15 text-amber-500">
                                                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19V6l12-3v13M9 19c0 1.105-1.343 2-3 2s-3-.895-3-2 1.343-2 3-2 3 .895 3 2zm12-3c0 1.105-1.343 2-3 2s-3-.895-3-2 1.343-2 3-2 3 .895 3 2z"/>
                                                            </svg>
                                                        </div>
                                                    </div>
                                                @else
                                                    <div class="flex h-full w-full items-center justify-center">
                                                        <div class="flex h-11 w-11 items-center justify-center rounded-full bg-gray-500/15 text-gray-500 dark:text-gray-400">
                                                            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                                                            </svg>
                                                        </div>
                                                    </div>
                                                @endif

                                                {{-- Selected checkmark --}}
                                                @if($is_selected)
                                                    <div class="absolute left-1.5 top-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-primary-500 text-white shadow">
                                                        <svg class="h-3 w-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/>
                                                        </svg>
                                                    </div>
                                                @endif

                                                @if($canWrite)
                                                {{-- Delete button --}}
                                                <div class="absolute right-1 top-1 hidden group-hover:block">
                                                    <x-filament::icon-button
                                                        icon="heroicon-o-trash"
                                                        color="danger"
                                                        size="sm"
                                                        wire:click.stop="deleteFile({{ \Illuminate\Support\Js::from($file['path']) }})"
                                                        wire:confirm="{{ __('filament-media-browser::messages.confirm_delete_file') }}"
                                                        :label="__('filament-media-browser::messages.delete')"
                                                        class="bg-white/80 backdrop-blur-sm dark:bg-gray-800/80"
                                                    />
                                                </div>
                                                @endif
                                            </div>

                                            {{-- Filename --}}
                                            <div class="bg-white px-2 py-1.5 dark:bg-gray-800/50">
                                                <p class="truncate text-center text-xs font-medium text-gray-600 dark:text-gray-300" title="{{ $file['name'] }}">{{ $file['name'] }}</p>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                {{-- Empty state --}}
                                <div class="flex flex-col items-center justify-center py-16">
                                    <div class="mb-4 rounded-full bg-gray-100 p-3 dark:bg-gray-500/20">
                                        <svg class="h-6 w-6 text-gray-400 dark:text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                        </svg>
                                    </div>
                                    <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('filament-media-browser::messages.no_files_found') }}</p>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Footer (Status Bar) --}}
                <div class="flex items-center justify-between gap-3 border-t border-gray-200 bg-gray-50 px-5 py-2.5 dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                        @if($selectedFileInfo && !$multiple)
                            <span class="font-medium text-gray-700 dark:text-gray-200">{{ $selectedFileInfo['name'] }}</span>
                            <span>·</span>
                            <span>{{ $selectedFileInfo['size'] }}</span>
                            @if($selectedFileInfo['dimensions'])
                                <span>·</span>
                                <span>{{ $selectedFileInfo['dimensions'] }}</span>
                            @endif
                        @else
                            <svg class="h-4 w-4 text-gray-400 dark:text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"/>
                            </svg>
                            <span>{{ __('filament-media-browser::messages.file_count', ['count' => $directoryStats['files']]) }}</span>
                            <span>·</span>
                            <span>{{ __('filament-media-browser::messages.folder_count', ['count' => $directoryStats['folders']]) }}</span>
                        @endif
                    </div>

                    @if($multiple)
                        <div class="flex items-center gap-3">
                            @if(count($selectedFiles) > 0)
                                <span class="text-xs font-semibold text-primary-600 dark:text-primary-400">
                                    {{ __('filament-media-browser::messages.selected_count', ['count' => count($selectedFiles)]) }}
                                </span>
                            @endif
                            <x-filament::button
                                color="primary"
                                size="sm"
                                icon="heroicon-o-check"
                                wire:click="confirmSelection"
                                :disabled="count($selectedFiles) === 0"
                            >
                                {{ __('filament-media-browser::messages.done') }}
                            </x-filament::button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
