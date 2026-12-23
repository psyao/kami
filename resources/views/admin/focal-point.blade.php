{{-- An image's Focal point, set on the whole image: by a click, the arrow keys on the marker, or the two values typed. `kami.js` holds the behaviour; the state is `x` and `y`, from 0 to 1. --}}
@php
    use Filament\Support\Icons\Heroicon;

    $id = $getId();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field" label-tag="div">
    <div
        role="group"
        aria-labelledby="{{ $id }}-label"
        class="kami-admin-focal"
        x-data="kamiFocalPoint({ state: $wire.{{ $applyStateBindingModifiers("\$entangle('{$getStatePath()}')") }}, messages: @js(trans('kami::admin.media.focal.messages')) })"
    >
        <p role="status" class="fi-sr-only" x-text="message"></p>

        {{-- Its proportions are the image's at any width, so a click means the same place on every screen. --}}
        <div class="kami-admin-focal-image" style="--kami-ratio: {{ $ratio }}" x-on:click="point($event)">
            {{-- Decorative: the page's heading names the file (WCAG 1.1.1). --}}
            <img src="{{ $url }}" alt="" draggable="false">
            {{-- One slider for both axes, as ARIA has none in two dimensions: the text says both, and each value has its own input below. --}}
            <div
                x-ref="marker"
                role="slider"
                tabindex="0"
                class="kami-admin-focal-marker"
                aria-labelledby="{{ $id }}-label"
                aria-describedby="{{ $getAccessibilityAttributes()['aria-describedby'] }}"
                aria-valuemin="0"
                aria-valuemax="100"
                x-bind:aria-valuenow="percent('x')"
                x-bind:aria-valuetext="position"
                x-bind:style="{ left: `${percent('x')}%`, top: `${percent('y')}%` }"
                x-on:keydown="nudge($event)"
            ></div>
        </div>

        <div class="kami-admin-focal-values">
            @foreach (['x', 'y'] as $axis)
                <div>
                    <label for="{{ $id }}-{{ $axis }}">{{ __("kami::admin.media.focal.{$axis}") }}</label>
                    <x-filament::input.wrapper>
                        {{-- `any`: a point set from code may hold a tenth of a percent, and the browser's arrows still step by 1. --}}
                        <x-filament::input
                            type="number"
                            min="0"
                            max="100"
                            step="any"
                            autocomplete="off"
                            id="{{ $id }}-{{ $axis }}"
                            x-bind:value="percent('{{ $axis }}')"
                            x-on:change="type('{{ $axis }}', $el)"
                        />
                    </x-filament::input.wrapper>
                </div>
            @endforeach
            <x-filament::button color="gray" :icon="Heroicon::OutlinedArrowUturnLeft" x-on:click="centre">{{ __('kami::admin.media.focal.reset') }}</x-filament::button>
        </div>
    </div>
</x-dynamic-component>
