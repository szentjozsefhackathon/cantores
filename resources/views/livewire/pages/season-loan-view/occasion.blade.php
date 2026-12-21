{{-- One occasion's own page. A member comes back to it for the music, again and
     again, and says once at most whether they are coming: so what there is to
     sing from stands first, booklets before the rest, and the list of names
     waits folded up underneath. --}}
@php
    $materials = $event->attachments->filter(fn ($attachment) => $attachment->memberUrl() !== null);
    [$booklets, $others] = $materials->partition(fn ($attachment) => $attachment->lendable instanceof \App\Models\Booklet);
    $answerCounts = array_filter($event->attendanceCounts());
@endphp

<div class="flex items-center justify-between gap-2">
    <flux:button size="sm" variant="ghost" icon="arrow-left" class="min-w-0" :href="route('season.loan', ['token' => $loanToken])" wire:navigate :title="__('Whole season')">
        <span class="truncate">{{ $this->season->name }}</span>
    </flux:button>
    <div x-data="{ copied: false }" class="shrink-0">
        <flux:button
            size="sm"
            variant="ghost"
            icon="clipboard-copy"
            :title="__('Copy link to this date')"
            :aria-label="__('Copy link to this date')"
            x-on:click="navigator.clipboard.writeText(window.location.href).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
        >
            <span x-show="! copied" class="max-sm:hidden">{{ __('Copy link to this date') }}</span>
            <span x-show="copied" x-cloak>{{ __('Copied') }}</span>
        </flux:button>
    </div>
</div>

<flux:card
    @class([
        'space-y-5 border-l-4 p-4 sm:p-6',
        $event->celebration?->liturgicalBorderColorClass() ?? 'border-l-zinc-300! dark:border-l-zinc-600!',
    ])
>
    <div>
        <div class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
            {{ $event->date->translatedFormat('Y. F j., l') }}
            @if($event->timeLabel())
                · {{ $event->timeLabel() }}
            @endif
        </div>
        <flux:heading size="xl" level="1">{{ $event->name }}</flux:heading>
        @if($event->celebration && $event->celebration->name !== $event->name)
            <flux:text>{{ $event->celebration->name }}</flux:text>
        @endif
        @if($event->note)
            <flux:text class="mt-2 whitespace-pre-line">{{ $event->note }}</flux:text>
        @endif
        @if($ownerName)
            <flux:text class="mt-1 text-xs">{{ __('Shared by :name', ['name' => $ownerName]) }}</flux:text>
        @endif
    </div>

    <section class="space-y-3" aria-labelledby="materials-heading">
        <flux:heading size="lg" level="2" id="materials-heading">{{ __('Materials') }}</flux:heading>

        @foreach($booklets as $attachment)
            <a
                wire:key="material-{{ $attachment->id }}"
                href="{{ $attachment->memberUrl() }}"
                target="_blank"
                rel="noopener noreferrer"
                class="flex items-center gap-4 rounded-xl bg-accent p-4 text-accent-foreground shadow-sm transition hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:p-5"
            >
                <flux:icon :name="$attachment->icon()" class="size-9 shrink-0" />
                <span class="min-w-0 flex-1">
                    <span class="block text-lg font-semibold leading-snug break-words">{{ $attachment->title() }}</span>
                    <span class="block text-sm opacity-80">{{ __('Booklet – read it on screen or download it as a PDF') }}</span>
                </span>
                <flux:icon name="chevron-right" variant="mini" class="shrink-0" />
            </a>
        @endforeach

        @foreach($others as $attachment)
            <a
                wire:key="material-{{ $attachment->id }}"
                href="{{ $attachment->memberUrl() }}"
                target="_blank"
                rel="noopener noreferrer"
                class="flex items-center gap-4 rounded-xl border border-zinc-200 p-3 transition hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:px-5 dark:border-zinc-600 dark:hover:bg-zinc-700/50"
            >
                <flux:icon :name="$attachment->icon()" class="size-6 shrink-0 text-zinc-500 dark:text-zinc-400" />
                <span class="min-w-0 flex-1">
                    <span class="block font-medium break-words text-zinc-800 dark:text-white">{{ $attachment->title() }}</span>
                    <span class="block truncate text-sm text-zinc-500 dark:text-zinc-400">{{ $attachment->isLink() ? (parse_url($attachment->url, PHP_URL_HOST) ?: __('Link')) : __('Music plan') }}</span>
                </span>
                <flux:icon :name="$attachment->isLink() ? 'arrow-top-right-on-square' : 'chevron-right'" variant="mini" class="shrink-0 text-zinc-400" />
            </a>
        @endforeach

        @if($materials->isEmpty())
            <flux:text>{{ __('Nothing has been attached to this date yet.') }}</flux:text>
        @endif
    </section>
</flux:card>

<div x-data="{ open: false }" class="rounded-xl border border-zinc-200 dark:border-zinc-700">
    <button
        type="button"
        x-on:click="open = ! open"
        x-bind:aria-expanded="open"
        aria-expanded="false"
        aria-controls="attendance-panel"
        class="flex w-full flex-wrap items-center gap-x-3 gap-y-1.5 rounded-xl px-4 py-3 text-left text-sm hover:bg-zinc-50 dark:hover:bg-zinc-700/50"
    >
        <flux:icon name="users" variant="mini" class="shrink-0 text-zinc-400" />
        <span class="font-medium text-zinc-700 dark:text-zinc-200">{{ __('Who is coming?') }}</span>
        @foreach(\App\Enums\AttendanceStatus::cases() as $status)
            @if(isset($answerCounts[$status->value]))
                <span wire:key="count-{{ $status->value }}" class="text-zinc-500 dark:text-zinc-400">{{ $status->label() }}: {{ $answerCounts[$status->value] }}</span>
            @endif
        @endforeach
        <flux:icon name="chevron-down" variant="mini" class="ml-auto shrink-0 text-zinc-400 transition" x-bind:class="open && 'rotate-180'" />
    </button>
    <div id="attendance-panel" x-show="open" x-cloak class="space-y-3 border-t border-zinc-200 p-4 dark:border-zinc-700">
        @include('livewire.pages.season-loan-view.names')
        @include('livewire.pages.season-loan-view.attendance')
    </div>
</div>
