@props([
    // When there is nothing to print, as an Alpine expression.
    'empty',
    // Drops the label on a narrow screen, for a bar that has no room for it.
    'compact' => false,
])

@php
    use App\Enums\BookletImposition;
@endphp

{{-- The preview sits beside the bar on a wide screen and far
     below it on a narrow one, so the news that the booklet is
     being laid out again is carried here too — by the one control
     that has to be out of use while it happens anyway. Flux draws
     its spinner over the button's own contents rather than in
     place of them, so nothing on the bar moves as it comes and
     goes; the label is left alone for the same reason.

     Whether it is spinning is decided here and nowhere else, so
     the morph is kept off its attributes as it is off the
     divider's: the server sends neither the spinner nor the
     disabling, and a morph landing mid-layout would take both
     away — leaving the button bright and clickable while the
     pages it would export are still being laid out.

     Here and nowhere else means the server too. A button that
     says it can spin is wired by Flux to spin while Livewire is
     busy, and one that names no action of its own is wired to
     every action there is — so opening a score's toolbar, or
     any other errand the page runs, set this spinning as though
     a PDF were being made. Naming the export as its errand ends
     that: the export never goes to the server, so nothing the
     server does can claim this button again. --}}
{{-- Three ways out, one button. What differs between them is not
     the booklet but the paper it is printed on, which is the
     printer's business rather than the editor's — so the sizes
     live behind the button that starts the download instead of
     as a fourth knob on the bar beside the page size, where they
     would read as something the pages themselves depend on.

     A booklet already laid out on A4 can only be printed one
     page to the sheet, and those two items are disabled rather
     than hidden: a menu that changes shape with the page size
     hides the fact that the feature exists at all. --}}
<flux:dropdown position="bottom" align="end">
    <flux:button
        size="sm"
        variant="primary"
        icon="arrow-down-tray"
        icon-trailing="chevron-down"
        :loading="true"
        wire:target="exportPdf"
        wire:ignore.self
        x-bind:data-loading="busy || exporting ? '' : false"
        x-bind:disabled="exporting || busy || {{ $empty }}"
        :aria-label="__('Download PDF')"
    >
        <span @class(['max-sm:hidden' => $compact])>{{ __('Download PDF') }}</span>
    </flux:button>

    <flux:menu>
        <flux:menu.item
            icon="document"
            x-on:click="exportPdf('{{ BookletImposition::Full->value }}')"
        >
            {{ BookletImposition::Full->label() }}
        </flux:menu.item>

        <flux:menu.item
            icon="view-columns"
            x-on:click="exportPdf('{{ BookletImposition::TwoUp->value }}')"
            x-bind:disabled="!imposes('{{ BookletImposition::TwoUp->value }}')"
        >
            {{ BookletImposition::TwoUp->label() }}
        </flux:menu.item>

        <flux:menu.item
            icon="book-open"
            x-on:click="exportPdf('{{ BookletImposition::Booklet->value }}')"
            x-bind:disabled="!imposes('{{ BookletImposition::Booklet->value }}')"
        >
            {{ BookletImposition::Booklet->label() }}
        </flux:menu.item>

        <flux:menu.separator x-show="!imposes('{{ BookletImposition::Booklet->value }}')" x-cloak />

        <p
            class="px-2 py-1.5 text-xs text-zinc-500 dark:text-zinc-400"
            x-show="!imposes('{{ BookletImposition::Booklet->value }}')"
            x-cloak
        >
            {{ __('A4 pages are already the size of the paper. Choose A5 or A6 to print several to a sheet.') }}
        </p>
    </flux:menu>
</flux:dropdown>
