<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <x-kami::seo />
    <link rel="stylesheet" href="/workbench.css">
</head>
<body>
    <x-kami::preview-banner />
    <main>
        <h1>{{ $entry->title }}</h1>
        <x-kami::image :media="$entry->cover" preset="card" eager />
        <p>{{ $entry->client }}</p>
        @if ($entry->links)
            <ul>
                @foreach ($entry->links as $link)
                    <li><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
                @endforeach
            </ul>
        @endif
        @if ($entry->address)
            <address>{{ $entry->address['street'] }}, {{ $entry->address['city'] }}</address>
        @endif
        @if ($entry->related->isNotEmpty())
            <ul>
                @foreach ($entry->related as $related)
                    <li><a href="{{ $related->url() }}">{{ $related->title }}</a></li>
                @endforeach
            </ul>
        @endif
        @if ($entry->tags->isNotEmpty())
            <ul>
                @foreach ($entry->tags as $tag)
                    <li>{{ $tag->title }}</li>
                @endforeach
            </ul>
        @endif
        @if ($entry->gallery->isNotEmpty())
            <ul class="gallery">
                @foreach ($entry->gallery->filter->isImage() as $picture)
                    {{-- The image's alt text names the link; one without any leaves it to the link. --}}
                    <li><a href="{{ $picture->url('original') }}"@if ($picture->isDecorative() || $picture->alt() === null) aria-label="Image {{ $loop->iteration }}"@endif><x-kami::image :media="$picture" preset="card" sizes="(min-width: 60rem) 20rem, 50vw" /></a></li>
                @endforeach
            </ul>
        @endif
    </main>
</body>
</html>
