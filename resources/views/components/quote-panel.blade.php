{{--
    How a quote picture is set: its picture, where the words stand, and how they
    look. One panel for a booklet's row and a deck's, both of which bring the
    `quote` and `picture` properties with App\Concerns\EditsQuoteImage.

    Every control is saved as it is moved, and the slide or the page beside the
    list is the preview: there is no second one here to disagree with it.
--}}
@props([
    'quote',
    'pictureUrl' => null,
    'paper' => false,
])

@php
    use App\Support\BookletSettingFields;
    use App\Support\QuoteFields;

    $over = $quote['layout'] === 'over';
@endphp

<div class="mt-3 space-y-3" data-quote-panel>
    <flux:input
        size="sm"
        wire:model.live.debounce.600ms="quote.citation"
        maxlength="{{ QuoteFields::MAX_CITATION }}"
        :label="__('Source of the quote')"
        :placeholder="__('e.g. Jn 8,12')"
    />

    <div
        x-data="quotePicture"
        x-on:dragover.prevent="dropping = true"
        x-on:dragleave.prevent="dropping = false"
        x-on:drop.prevent="dropping = false; choose($event.dataTransfer.files[0])"
        class="flex flex-wrap items-center gap-3 rounded-lg border border-dashed border-zinc-300 p-2 dark:border-zinc-600"
        x-bind:class="dropping ? '!border-blue-500' : ''"
    >
        @if($pictureUrl)
            <img src="{{ $pictureUrl }}" alt="" class="h-16 max-w-32 rounded object-contain" data-quote-thumbnail />
        @endif

        <input
            type="file"
            accept="image/*"
            class="hidden"
            x-ref="file"
            x-on:change="choose($event.target.files[0]); $event.target.value = ''"
        />

        <flux:button size="sm" icon="photo" x-on:click="$refs.file.click()" x-bind:disabled="uploading">
            {{ $pictureUrl ? __('Replace picture') : __('Choose a picture') }}
        </flux:button>

        @if($pictureUrl)
            <flux:button size="sm" variant="ghost" icon="trash" wire:click="removePicture">{{ __('Remove picture') }}</flux:button>
        @else
            <span class="text-xs text-zinc-500" x-show="!uploading">{{ __('or drop one here — a quote may also stand without a picture') }}</span>
        @endif

        <span class="text-xs text-zinc-500" x-show="uploading" x-cloak>{{ __('Uploading…') }}</span>
        <span class="w-full text-xs text-red-600 dark:text-red-400" x-show="failed" x-cloak>{{ __('This picture could not be uploaded. Try a JPEG or PNG file.') }}</span>
        <flux:error name="picture" class="w-full" />
    </div>

    <div class="grid grid-cols-2 gap-x-3 gap-y-2 sm:grid-cols-3">
        @if($pictureUrl)
            <flux:select size="sm" wire:model.live="quote.layout" :label="__('Picture placement')">
                @foreach(QuoteFields::choices('layout') as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        @unless($pictureUrl && $quote['layout'] === 'above')
            <flux:select size="sm" wire:model.live="quote.position" :label="__('Text position')">
                @foreach(QuoteFields::choices('position') as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        @endunless

        <flux:select size="sm" wire:model.live="quote.align" :label="__('Text alignment')">
            @foreach(QuoteFields::choices('align') as $value => $label)
                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select size="sm" wire:model.live="quote.font" :label="__('Font')">
            @foreach(BookletSettingFields::selectableFonts() as $font)
                <flux:select.option :value="$font">{{ $font }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select size="sm" wire:model.live="quote.ink" :label="__('Text color')">
            @foreach(QuoteFields::choices('ink') as $value => $label)
                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>

        @if($pictureUrl)
            <flux:select size="sm" wire:model.live="quote.fit" :label="__('Picture size')">
                @foreach(QuoteFields::choices('fit') as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif

        @if($paper)
            <flux:select size="sm" wire:model.live="quote.shape" :label="__('Frame shape')">
                @foreach(QuoteFields::choices('shape') as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        @endif
    </div>

    <div class="flex flex-wrap gap-x-6 gap-y-2">
        <flux:switch wire:model.live="quote.italic" :label="__('Italic')" align="left" />
        <flux:switch wire:model.live="quote.bold" :label="__('Bold')" align="left" />
    </div>

    <div class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
        @php
            $sliders = array_filter([
                'scale' => [__('Text size (×)'), 0.4, 3, 0.05, true],
                'width' => [__('Width (%)'), 30, 100, 5, $paper],
                'shade' => [__('Darkening of the picture'), 0, 90, 2, $pictureUrl && $over],
                'focusX' => [__('Visible part, left to right'), 0, 100, 5, $pictureUrl && $quote['fit'] === 'cover'],
                'focusY' => [__('Visible part, top to bottom'), 0, 100, 5, $pictureUrl && $quote['fit'] === 'cover'],
            ], fn (array $slider): bool => (bool) $slider[4]);
        @endphp

        @foreach($sliders as $key => [$label, $min, $max, $step])
            <label class="block text-xs text-zinc-600 dark:text-zinc-300" wire:key="quote-slider-{{ $key }}">
                {{ $label }}
                <input
                    type="range"
                    min="{{ $min }}"
                    max="{{ $max }}"
                    step="{{ $step }}"
                    wire:model.live.debounce.300ms="quote.{{ $key }}"
                    class="mt-1 block w-full accent-blue-600"
                />
            </label>
        @endforeach
    </div>
</div>
