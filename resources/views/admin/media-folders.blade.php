{{-- The folders inside the one the library shows, each a link to its own address. --}}
@if ($folders !== [])
    <nav aria-label="{{ __('kami::admin.media.folders.label') }}">
        <ul class="kami-admin-folders">
            @foreach ($folders as $url => $name)
                <li>
                    <x-filament::button tag="a" color="gray" :href="$url" :icon="\Filament\Support\Icons\Heroicon::OutlinedFolder">{{ $name }}</x-filament::button>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
