<div class="py-6">
    <div class="mx-auto w-full max-w-3xl space-y-4 px-4 sm:px-6">
        @if($this->isOwner)
            <flux:callout variant="secondary" icon="eye" inline>
                <flux:callout.text>{{ __('This is what the choir sees on the link. What you write here is saved like anyone else\'s answer.') }}</flux:callout.text>
                <x-slot name="actions">
                    <flux:button size="sm" icon="pencil" :href="route('seasons.edit', ['season' => $seasonId])">{{ __('Edit season') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endif

        @if($eventId !== null)
            @foreach($this->events as $event)
                @include('livewire.pages.season-loan-view.occasion')
            @endforeach
        @else
            <flux:card class="space-y-2 p-4 sm:p-5">
                <div class="flex flex-wrap items-center gap-2">
                    <flux:icon name="calendar-days" class="text-zinc-400" />
                    <flux:heading size="xl">{{ $this->season->name }}</flux:heading>
                </div>
                @if($ownerName)
                    <flux:text class="text-sm">{{ __('Shared by :name', ['name' => $ownerName]) }}</flux:text>
                @endif
                @if($this->season->description)
                    <flux:text class="whitespace-pre-line">{{ $this->season->description }}</flux:text>
                @endif
            </flux:card>

            {{-- No sign-in and no "who are you": names are written under the dates. --}}
            <flux:card class="space-y-2 p-4 sm:p-5">
                @include('livewire.pages.season-loan-view.names')
            </flux:card>

            @if($this->pastCount > 0)
                <div class="flex justify-end">
                    <flux:switch wire:model.live="showPast" :label="__('Show past dates (:count)', ['count' => $this->pastCount])" align="left" />
                </div>
            @endif

            @forelse($this->events as $event)
                <flux:card
                    wire:key="event-{{ $event->id }}"
                    @class([
                        'space-y-3 border-l-4 p-4 sm:p-5',
                        $event->celebration?->liturgicalBorderColorClass() ?? 'border-l-zinc-300! dark:border-l-zinc-600!',
                        'opacity-60' => $event->isPast(),
                    ])
                >
                    <div>
                        <div class="text-xs font-medium uppercase tracking-wide text-zinc-500">
                            {{ $event->date->translatedFormat('Y. F j., l') }}
                            @if($event->timeLabel())
                                · {{ $event->timeLabel() }}
                            @endif
                        </div>
                        <flux:heading size="lg">
                            <a href="{{ route('season.loan.event', ['token' => $loanToken, 'event' => $event->id]) }}" wire:navigate class="hover:underline">{{ $event->name }}</a>
                        </flux:heading>
                        @if($event->celebration && $event->celebration->name !== $event->name)
                            <flux:text class="text-sm">{{ $event->celebration->name }}</flux:text>
                        @endif
                        @if($event->note)
                            <flux:text class="mt-1 whitespace-pre-line text-sm">{{ $event->note }}</flux:text>
                        @endif
                    </div>

                    @php($links = $event->attachments->filter(fn ($attachment) => $attachment->memberUrl() !== null))
                    @if($links->isNotEmpty())
                        <div class="flex flex-wrap gap-1.5">
                            @foreach($links as $attachment)
                                <flux:button
                                    size="sm"
                                    wire:key="link-{{ $attachment->id }}"
                                    :icon="$attachment->icon()"
                                    :href="$attachment->memberUrl()"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {{ $attachment->title() }}
                                </flux:button>
                            @endforeach
                        </div>
                    @endif

                    <div class="space-y-3 border-t border-zinc-100 pt-3 dark:border-zinc-700/50">
                        @include('livewire.pages.season-loan-view.attendance')
                    </div>
                </flux:card>
            @empty
                <flux:callout variant="secondary" icon="calendar-days" class="border-dashed">
                    <flux:callout.text>{{ __('There are no upcoming dates in this season yet.') }}</flux:callout.text>
                </flux:callout>
            @endforelse
        @endif
    </div>
</div>
