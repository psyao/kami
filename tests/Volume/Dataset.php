<?php

declare(strict_types=1);

namespace Psyao\Kami\Tests\Volume;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Entries and Media by batched inserts rather than `SaveEntry` and `SaveMedia`, to stay fast, in the shape they store: two Locales, Shared values, relations in pick order.
 * Nearly all Entries are one orderable type whose Positions tie, the worst case a site can reach: a type made orderable after the fact.
 */
final class Dataset
{
    public const int ENTRIES = 30_000;

    public const int MEDIA = 50_000;

    /** The items of the folder `Gallery`, the oldest ones: more than the 718 pictures of one Entry, and past the 1,000 added at once. */
    public const int GALLERY = 1_200;

    private const int BATCH = 500;

    private const array LOCALES = ['fr', 'en'];

    /** @var array<string, int> */
    private array $filled = ['tag' => 0, 'article' => 0, 'project' => 0];

    /** @var list<string> */
    private array $tags = [];

    /** @var list<string> */
    private array $articles = [];

    /** @var list<string> `Gallery` first. */
    private array $folders = [];

    private int $media = 0;

    /** Up to this many Entries: one in sixty is a Tag, one in sixty an Article, the rest Projects. */
    public function fill(int $entries): void
    {
        $this->add('tag', (int) ($entries / 60));
        $this->add('article', (int) ($entries / 60));
        $this->add('project', $entries - (int) ($entries / 60) * 2);
    }

    private function add(string $type, int $upTo): void
    {
        foreach (array_chunk($upTo > $this->filled[$type] ? range($this->filled[$type] + 1, $upTo) : [], self::BATCH) as $numbers) {
            $tables = [];

            foreach ($numbers as $number) {
                $this->entry($type, $number, $tables);
            }

            $this->insert($tables);
        }

        $this->filled[$type] = $upTo;
    }

    /**
     * Up to this many Media items, no file on disk: 20 uploaded in the same second, one in twenty a document, one in ten of the images with no
     * French alt text, one in ten in no folder, every document among them, the others about 225 to a folder two levels down, but for `Gallery`'s images.
     */
    public function fillMedia(int $upTo): void
    {
        if ($this->folders === []) {
            $this->addFolders();
        }

        foreach (array_chunk(range($this->media + 1, $upTo), self::BATCH) as $numbers) {
            $tables = [];

            foreach ($numbers as $number) {
                $this->mediaItem($number, $tables);
            }

            $this->insert($tables);
        }

        $this->media = $upTo;
    }

    /** Ten years of twenty events. */
    private function addFolders(): void
    {
        $now = Carbon::now('UTC');
        $tables = [];

        foreach (range(1, 10) as $year) {
            $tables['kami_media_folders'][] = ['id' => $parent = (string) Str::ulid(), 'site' => 'default', 'parent_id' => null, 'name' => "Year {$year}", 'created_at' => $now, 'updated_at' => $now];

            foreach (range(1, 20) as $event) {
                $name = $this->folders === [] ? 'Gallery' : "Event {$event}";
                $tables['kami_media_folders'][] = ['id' => $this->folders[] = (string) Str::ulid(), 'site' => 'default', 'parent_id' => $parent, 'name' => $name, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        $this->insert($tables);
    }

    /** @param array<string, list<array<string, mixed>>> $tables By table, in insert order: the Media items first. */
    private function mediaItem(int $number, array &$tables): void
    {
        $inGallery = $number <= self::GALLERY;
        $isDocument = ! $inGallery && $number % 20 === 0;
        $uploaded = Carbon::parse('2020-01-01', 'UTC')->addHours(intdiv($number, 20));
        $id = (string) Str::ulid($uploaded);

        $tables['kami_media'][] = [
            'id' => $id, 'site' => 'default',
            'folder_id' => match (true) {
                $inGallery => $this->folders[0],
                $number % 10 === 0 => null,
                default => $this->folders[1 + intdiv($number, 250) % (count($this->folders) - 1)],
            },
            'file' => "media/{$id}/original", 'name' => ($isDocument ? 'document' : 'picture') . "-{$number}",
            ...($isDocument ? ['mime' => 'application/pdf', 'family' => 'document', 'width' => null, 'height' => null] : ['mime' => 'image/jpeg', 'family' => 'image', 'width' => 4000, 'height' => 3000]),
            'size' => 2_000_000 + $number, 'checksum' => hash('sha256', (string) $number), 'decorative' => false, 'credit' => null, 'created_at' => $uploaded, 'updated_at' => $uploaded,
        ];

        foreach ($isDocument ? [] : ($number % 10 === 1 ? ['en'] : self::LOCALES) as $locale) {
            $tables['kami_media_translations'][] = ['id' => (string) Str::ulid(), 'media_id' => $id, 'locale' => $locale, 'alt' => "Scene {$number} in {$locale}", 'caption' => null];
        }
    }

    /** @param array<string, list<array<string, mixed>>> $tables */
    private function insert(array $tables): void
    {
        foreach ($tables as $table => $rows) {
            foreach (array_chunk($rows, self::BATCH) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }

    /** @param array<string, list<array<string, mixed>>> $tables By table, in insert order: the Entries first. */
    private function entry(string $type, int $number, array &$tables): void
    {
        $id = (string) Str::ulid();
        $now = Carbon::now('UTC');
        $tables['kami_entries'][] = ['id' => $id, 'site' => 'default', 'type' => $type, 'position' => 0, 'parent_id' => null, 'created_at' => $now, 'updated_at' => $now];
        $translation = ['status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'entry_id' => $id];

        if ($type === 'tag') {
            $this->tags[] = $id;
            $tables['kami_translations'][] = [...$translation, 'id' => (string) Str::ulid(), 'locale' => '*', 'title' => "Tag {$number}", 'slug' => null];

            return;
        }

        if ($type === 'article') {
            $this->articles[] = $id;
        }

        $tables["kami_type_{$type}"][] = ['entry_id' => $id, 'locale' => '*', ...($type === 'article' ? ['author' => "Author {$number}", 'summary' => null] : ['client' => "Client {$number}", 'story' => null])];
        $prefix = $type === 'article' ? 'articles' : 'project';

        foreach (self::LOCALES as $locale) {
            $slug = "{$type}-{$number}";
            $tables['kami_translations'][] = [...$translation, 'id' => (string) Str::ulid(), 'locale' => $locale, 'title' => Str::headline($slug), 'slug' => $slug];
            $tables['kami_paths'][] = ['id' => (string) Str::ulid(), 'site' => 'default', 'locale' => $locale, 'path' => "{$prefix}/{$slug}", 'entry_id' => $id, 'status' => 200];
            $tables["kami_type_{$type}"][] = ['entry_id' => $id, 'locale' => $locale, ...($type === 'article' ? ['author' => null, 'summary' => "Summary {$number}"] : ['client' => null, 'story' => "Story {$number}"])];

        }

        if ($type === 'project') {
            $targets = ['tags' => [$this->tags[$number % count($this->tags)], $this->tags[($number + 1) % count($this->tags)], $this->tags[($number + 2) % count($this->tags)]], 'related' => [$this->articles[$number % count($this->articles)]]];

            foreach ($targets as $field => $ids) {
                foreach ($ids as $position => $target) {
                    $tables['kami_references'][] = ['id' => (string) Str::ulid(), 'source_entry_id' => $id, 'field' => $field, 'locale' => null, 'target_entry_id' => $target, 'target_media_id' => null, 'position' => $position];
                }
            }
        }
    }
}
