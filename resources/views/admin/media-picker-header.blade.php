{{-- Above the library's table in a multiple Media Field's modal: the folders, opened in place, and "Add all". `kami.js` holds the behaviour. --}}
<div class="kami-admin-media-picker">
    @if ($path !== [])
        <div class="kami-admin-media-picker-folders" x-data="kamiMediaFolders">
            <nav class="fi-breadcrumbs" aria-label="{{ __('filament::components/breadcrumbs.label') }}">
                <ol class="fi-breadcrumbs-list">
                    @foreach ($path as $id => $name)
                        <li class="fi-breadcrumbs-item">
                            @unless ($loop->first)
                                <span class="fi-breadcrumbs-item-separator" aria-hidden="true">/</span>
                            @endunless
                            @if ($loop->last)
                                {{-- Takes the focus once a folder is open, as the button that opened it is gone. --}}
                                <span class="fi-breadcrumbs-item-label" aria-current="true" tabindex="-1" wire:key="open.{{ $id }}" x-init="opened($el)">{{ $name }}</span>
                            @else
                                <button type="button" class="fi-breadcrumbs-item-label" x-on:click="open(@js((string) $id))">{{ $name }}</button>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </nav>
            @if ($folders !== [])
                <nav aria-label="{{ __('kami::admin.media.folders.label') }}">
                    <ul class="kami-admin-folders">
                        @foreach ($folders as $id => $name)
                            <li wire:key="folder.{{ $id }}">
                                <x-filament::button color="gray" size="sm" :icon="\Filament\Support\Icons\Heroicon::OutlinedFolder" x-on:click="open({{ \Illuminate\Support\Js::from((string) $id) }})">{{ $name }}</x-filament::button>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            @endif
        </div>
    @endif

    {{-- New once the table lists something else: a refusal speaks of what it listed. --}}
    <div class="kami-admin-media-picker-all" wire:key="add-all.{{ $listed }}" x-data="kamiAddAll({ max: @js($max), messages: @js(trans('kami::admin.media.grid.add_all_messages')) })">
        <x-filament::button color="gray" size="sm" x-on:click="addAll" x-bind:disabled="busy">{{ __('kami::admin.media.grid.add_all') }}</x-filament::button>
        <p role="alert" x-text="message"></p>
    </div>
</div>
