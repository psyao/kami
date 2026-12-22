{{-- The folders inside the one the library shows, each a link to its own address. --}}
@if ($folders !== [])
    <nav aria-label="{{ __('kami::admin.media.folders.label') }}">
        <ul class="kami-admin-folders">
            @foreach ($folders as $url => $name)
                <li>
                    <a {{ \Filament\Support\generate_href_html($url) }}>
                        {{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedFolder) }}
                        {{ $name }}
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>
@endif
