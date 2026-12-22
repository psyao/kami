<main>
    <h1>{{ $entry->title }}</h1>
    @foreach ($entry->gallery as $picture)
        <x-kami::image :media="$picture" preset="card" />
    @endforeach
</main>
