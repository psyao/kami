<?php

declare(strict_types=1);

namespace Psyao\Kami\Content\Internal;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Fields\Field;
use Psyao\Kami\Content\Fields\Media as MediaField;
use Psyao\Kami\Media\Media;

/**
 * The one way relation and Media Fields reach `kami_references` (ADR 0005). The `'*'` key stands for a shared Reference's null `locale`, as in a type's table.
 *
 * @internal
 */
final class References
{
    private const string TABLE = 'kami_references';

    /**
     * The target ids in pick order.
     *
     * @param  array<string>  $entries
     * @param  array<string>  $handles
     * @return array<string, array<string, array<string, list<string>>>> By source Entry, Locale and handle.
     */
    public static function stored(array $entries, array $handles): array
    {
        $stored = [];

        foreach (DB::table(self::TABLE)->whereIn('source_entry_id', $entries)->whereIn('field', $handles)->orderBy('position')->get() as $row) {
            /** @var object{source_entry_id: string, locale: string|null, field: string, target_entry_id: string|null, target_media_id: string|null} $row */
            $stored[$row->source_entry_id][$row->locale ?? '*'][$row->field][] = (string) ($row->target_entry_id ?? $row->target_media_id);
        }

        return $stored;
    }

    /**
     * Rebuilds one Field's rows in one Locale; no id stores no row, which is what blank means for Fallback.
     *
     * @param  list<string>  $targets
     */
    public static function replace(string $entry, Field $field, ?string $locale, array $targets): void
    {
        self::replaceTargets($entry, $field->handle, $locale, self::byKind($field, $targets));
    }

    /**
     * A relation or Media Field's ids as `replaceTargets()` takes them.
     *
     * @param  list<string>  $targets
     * @return array{entries: list<string>, media: list<string>}
     */
    public static function byKind(Field $field, array $targets): array
    {
        return $field instanceof MediaField ? ['entries' => [], 'media' => $targets] : ['entries' => $targets, 'media' => []];
    }

    /**
     * Rebuilds the rows under a handle in one Locale, Entries and Media items alike: a relation or Media Field's, or a document's (#624).
     *
     * @param  array{entries: list<string>, media: list<string>}  $targets
     */
    public static function replaceTargets(string $entry, string $handle, ?string $locale, array $targets): void
    {
        DB::table(self::TABLE)->where(['source_entry_id' => $entry, 'field' => $handle, 'locale' => $locale])->delete();

        $rows = [
            ...array_map(fn (string $target): array => ['target_entry_id' => $target, 'target_media_id' => null], $targets['entries']),
            ...array_map(fn (string $target): array => ['target_entry_id' => null, 'target_media_id' => $target], $targets['media']),
        ];

        DB::table(self::TABLE)->insert(array_map(fn (array $target, int $position): array => [
            'id' => (string) Str::ulid(),
            'source_entry_id' => $entry,
            'field' => $handle,
            'locale' => $locale,
            ...$target,
            'position' => $position,
        ], $rows, array_keys($rows)));
    }

    /**
     * A relation or Media Field's rule, on the Field itself so an error names the Field, not a row: distinct ids, all linkable, in one query.
     *
     * @param  Closure(): Builder<covariant Model>  $linkable
     */
    public static function targetsRule(Closure $linkable): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($linkable): void {
            if (! is_array($value)) {
                return;
            }

            $ids = array_filter($value, is_string(...));

            if (count(array_unique($ids)) !== count($value)) {
                $fail(__(count($ids) === count($value) ? 'validation.distinct' : 'validation.exists'));

                return;
            }

            if ($linkable()->whereKey($ids)->count() !== count($ids)) {
                $fail(__('validation.exists'));
            }
        };
    }

    /**
     * For a write the database refused: each value linking to an Entry or a Media item deleted since the validation found it is refused as one that does not exist, a rich text on its Field as a whole, and any other error goes on.
     * To call once the write's transaction has rolled back, as PostgreSQL answers nothing before.
     *
     * @param  array<string, array{entries: array<string>, media: array<string>}>  $links  By the value's key.
     * @param  array<string, string>  $names  What the validation calls each value.
     *
     * @throws QueryException
     * @throws ValidationException
     */
    public static function refuse(QueryException $exception, array $links, array $names): never
    {
        $errors = [];

        foreach ($links as $key => $targets) {
            if (self::missing($targets) !== []) {
                $errors[$key] = __('validation.exists', ['attribute' => $names[$key] ?? $key]);
            }
        }

        throw $errors === [] ? $exception : ValidationException::withMessages($errors);
    }

    /**
     * The ids with no row, as last committed: inside a longer transaction, a plain read on InnoDB would still find them. The rows found stay locked until the end of the transaction.
     *
     * @param  array{entries: array<string>, media: array<string>}  $targets
     * @return list<string> Of both kinds: two ULIDs never meet.
     */
    public static function missing(array $targets): array
    {
        $missing = [];

        foreach (['kami_entries' => $targets['entries'], 'kami_media' => $targets['media']] as $table => $ids) {
            $found = $ids === [] ? [] : DB::table($table)->whereIn('id', $ids)->sharedLock()->pluck('id')->all();
            array_push($missing, ...array_diff($ids, array_filter($found, is_string(...))));
        }

        return $missing;
    }

    /**
     * One Entry's stored ids, by kind of target: what the relation Fields link, what the Media Fields link.
     *
     * @param  array<string, array<string, list<string>>>  $byLocale  By Locale and handle, as `stored()` gives an Entry's.
     * @param  array<Field>  $fields  Its type's relation and Media Fields to read.
     * @return array{entries: list<string>, media: list<string>}
     */
    public static function split(array $byLocale, array $fields): array
    {
        $split = ['entries' => [], 'media' => []];

        foreach ($fields as $field) {
            foreach ($byLocale as $handles) {
                array_push($split[$field instanceof MediaField ? 'media' : 'entries'], ...$handles[$field->handle] ?? []);
            }
        }

        return $split;
    }

    /**
     * The Media items by id, with their Translations: two queries, none for no id.
     *
     * @param  array<string>  $ids
     * @return array<string, Media>
     */
    public static function media(array $ids): array
    {
        $media = [];

        foreach ($ids === [] ? [] : Media::query()->whereKey(array_values(array_unique($ids)))->get() as $item) {
            $media[$item->id] = $item;
        }

        return $media;
    }

    /** Removes a Field's rows in every Locale. */
    public static function clear(string $entry, string $handle): void
    {
        DB::table(self::TABLE)->where(['source_entry_id' => $entry, 'field' => $handle])->delete();
    }

    /**
     * What links to an Entry through a relation Field, in any state, out of the Trash: "used by".
     *
     * @return Builder<Entry>
     */
    public static function sources(string $target): Builder
    {
        return Entry::query()->withUnpublished()->whereIn('id', DB::table(self::TABLE)->where('target_entry_id', $target)->select('source_entry_id'))->orderBy('id');
    }

    /**
     * What uses a Media item, in any state, the Trash included: "used by", and what keeps it from being deleted.
     *
     * @param  bool  $locked  Whether the References are read with a lock, for `EntryTitles::lockedBlockers()`: InnoDB does not extend the Entries' to a subquery.
     * @return Builder<Entry>
     */
    public static function mediaSources(string $media, bool $locked = false): Builder
    {
        $sources = DB::table(self::TABLE)->where('target_media_id', $media)->select('source_entry_id');

        return Entry::query()->withUnpublished()->withTrashed()->whereIn('id', $locked ? $sources->sharedLock() : $sources)->orderBy('id');
    }

    /**
     * The Media items an Entry uses, in any Locale.
     *
     * @return Builder<Media>
     */
    public static function mediaOf(string $entry): Builder
    {
        return Media::query()->whereIn('id', DB::table(self::TABLE)->where('source_entry_id', $entry)->whereNotNull('target_media_id')->select('target_media_id'));
    }

    /**
     * Gives Entries their relation and Media Fields: one query for the rows, then one Entry query per way of reading them, with its usual queries, and one for the Media items with their Translations.
     *
     * @param  array<Entry>  $entries
     * @param  array<string>  $handles  A handle that is no relation Field of an Entry's type is ignored for it.
     * @param  list<string>  $nested  What the targets load in turn.
     */
    public static function load(array $entries, array $handles, array $nested = []): void
    {
        foreach (collect($entries)->groupBy(fn (Entry $entry): string => $entry->readLocale() . '|' . (int) $entry->readsUnpublished()) as $group) {
            /** @var Entry $first */
            $first = $group->first();
            $stored = self::stored($group->map(fn (Entry $entry): string => $entry->id)->all(), $handles);
            $fields = $group->mapWithKeys(fn (Entry $entry): array => [$entry->id => array_filter($entry->contentType()?->relationFields() ?? [], fn (Field $field): bool => in_array($field->handle, $handles, true))]);
            $ids = $fields->map(fn (array $read, string $id): array => self::split($stored[$id] ?? [], $read));
            $entryIds = $ids->flatMap(fn (array $split): array => $split['entries'])->unique()->values()->all();
            $query = Entry::query()->readIn($first->readLocale())->with($nested);

            if ($first->readsUnpublished()) {
                $query->withUnpublished();
            }

            // Two ULIDs never meet, so Entries and Media items share one map.
            /** @var array<string, Model> $targets */
            $targets = [...$entryIds === [] ? [] : $query->whereIn('id', $entryIds)->get()->keyBy('id')->all(), ...self::media($ids->flatMap(fn (array $split): array => $split['media'])->all())];

            foreach ($group as $entry) {
                foreach ($fields[$entry->id] ?? [] as $field) {
                    $entry->setReferences($field->handle, array_map(fn (array $byHandle): array => $byHandle[$field->handle] ?? [], $stored[$entry->id] ?? []), $targets);
                }
            }
        }
    }
}
