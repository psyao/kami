{{-- A multiple Media Field: its items in order, each with its controls. `kami.js` holds the behaviour; the state is the list of ids. --}}
@php
    use Filament\Support\Icons\Heroicon;
    use Illuminate\Support\Js;

    $id = $getId();
    $key = $getLivewireKey();
    $locked = $isDisabled();
    $items = Js::from($field->items());
    $messages = trans('kami::admin.media.grid.messages');
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field" label-tag="div">
    <div
        role="group"
        aria-labelledby="{{ $id }}-label"
        {{ $getExtraAttributeBag()->merge(['aria-describedby' => $getAccessibilityAttributes()['aria-describedby']], escape: false)->class(['kami-admin-media-grid']) }}
        x-data="kamiMediaGrid({ state: $wire.{{ $applyStateBindingModifiers("\$entangle('{$getStatePath()}')") }}, messages: @js($messages) })"
    >
        {{-- Names and thumbnails, by id. Replaced when an answer brings others, as its key changes: the grid itself is the browser's (`wire:ignore`). --}}
        <div hidden wire:key="{{ $key }}.items.{{ md5((string) $items) }}" x-init="know({{ $items }})"></div>

        @unless ($locked)
            <div class="kami-admin-media-grid-actions" wire:key="{{ $key }}.actions">
                {{ $getAction('add') }}
                {{ $getAction('upload') }}
            </div>
        @endunless

        <div wire:ignore wire:key="{{ $key }}.grid.{{ $locked ? 'locked' : 'open' }}">
            <p role="status" class="fi-sr-only" x-text="message"></p>
            <div class="kami-admin-media-grid-bar">
                <p class="kami-admin-media-grid-count" x-text="say('count')"></p>
                @unless ($locked)
                    <x-filament::button color="gray" size="sm" x-ref="sort" x-show="count > 1" x-on:click="sort">{{ __('kami::admin.media.grid.sort') }}</x-filament::button>
                    <x-filament::button color="gray" size="sm" x-ref="undo" x-cloak x-show="undoable" x-on:click="undo">{{ __('kami::admin.media.grid.undo') }}</x-filament::button>
                    {{-- In the same bar: one of its own would push the thumbnails down at the first tick. --}}
                    <div class="kami-admin-media-grid-selection" x-cloak x-show="selection.length">
                        <p class="kami-admin-media-grid-count" role="status" x-text="fill('selected', { count: selection.length })"></p>
                        <x-filament::button color="danger" size="sm" x-on:click="removePicked">{{ __('kami::admin.media.grid.remove_selected') }}</x-filament::button>
                        <x-filament::button color="gray" size="sm" x-on:click="deselect">{{ __('kami::admin.media.grid.deselect') }}</x-filament::button>
                    </div>
                @endunless
            </div>

            <ul x-ref="list" @unless ($locked) x-sortable x-on:end.stop="drop($event)" @endunless>
                <template x-for="(id, index) in ids" x-bind:key="id">
                    <li x-bind:x-sortable-item="id">
                        @unless ($locked)
                            <input
                                type="checkbox"
                                autocomplete="off"
                                class="fi-checkbox-input kami-admin-media-grid-check"
                                x-bind:aria-label="say('select', id)"
                                x-bind:checked="picked[id]"
                                x-on:click="pick(id, $el.checked, $event.shiftKey)"
                            >
                        @endunless
                        <div class="kami-admin-media-grid-preview" @unless ($locked) x-sortable-handle @endunless>
                            {{-- Decorative: the name under it says what the item is (WCAG 1.1.1). --}}
                            <template x-if="items[id]?.url">
                                <img x-bind:src="items[id].url" alt="" loading="lazy" draggable="false">
                            </template>
                            <template x-if="! items[id]?.url">
                                <x-filament::icon :icon="Heroicon::OutlinedDocument" />
                            </template>
                        </div>
                        <span class="kami-admin-media-grid-name" x-text="name(id)"></span>
                        @unless ($locked)
                            <div class="kami-admin-media-grid-controls">
                                <button type="button" data-control="before" x-bind:aria-label="say('before', id)" x-bind:disabled="index === 0" x-on:click="move(id, index - 1, 'before')">
                                    <x-filament::icon :icon="Heroicon::ArrowLeft" />
                                </button>
                                <input
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="off"
                                    data-control="position"
                                    x-bind:aria-label="say('position', id)"
                                    x-bind:value="index + 1"
                                    x-on:keydown.enter.prevent="place(id, $el)"
                                    x-on:blur="place(id, $el, $event.relatedTarget)"
                                >
                                <button type="button" data-control="after" x-bind:aria-label="say('after', id)" x-bind:disabled="index === count - 1" x-on:click="move(id, index + 1, 'after')">
                                    <x-filament::icon :icon="Heroicon::ArrowRight" />
                                </button>
                                <button type="button" data-control="remove" x-bind:aria-label="say('remove', id)" x-on:click="remove(id)">
                                    <x-filament::icon :icon="Heroicon::XMark" />
                                </button>
                            </div>
                        @endunless
                    </li>
                </template>
            </ul>
        </div>
    </div>
</x-dynamic-component>
