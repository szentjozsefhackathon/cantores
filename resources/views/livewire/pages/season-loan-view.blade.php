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

        <flux:card class="space-y-2 p-4 sm:p-5">
            <div class="flex flex-wrap items-center gap-2">
                <flux:icon name="calendar-days" class="text-zinc-400" />
                <flux:heading size="xl">{{ $this->season->name }}</flux:heading>
            </div>
            @if($ownerName)
                <flux:text class="text-sm">{{ __('Shared by :name', ['name' => $ownerName]) }}</flux:text>
            @endif
            @if($this->season->description && $eventId === null)
                <flux:text class="whitespace-pre-line">{{ $this->season->description }}</flux:text>
            @endif
            @if($eventId !== null)
                <div class="flex flex-wrap gap-2 pt-1">
                    <flux:button size="sm" icon="arrow-left" :href="route('season.loan', ['token' => $loanToken])" wire:navigate>
                        {{ __('Whole season') }}
                    </flux:button>
                    <div x-data="{ copied: false }">
                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="clipboard-copy"
                            x-on:click="navigator.clipboard.writeText(window.location.href).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                        >
                            <span x-show="! copied">{{ __('Copy link to this date') }}</span>
                            <span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                        </flux:button>
                    </div>
                </div>
            @endif
        </flux:card>

        {{-- No sign-in and no "who are you": names are written under the dates. --}}
        <flux:card class="space-y-2 p-4 sm:p-5">
            <flux:text class="text-sm">
                {{ __('Write your name under the dates you are coming to — or the name of anyone you know is coming. It is just to help everyone see who to expect; you can change it any time.') }}
            </flux:text>
            @if($this->myMembers->isNotEmpty())
                <div class="flex flex-wrap items-center gap-1.5 text-sm">
                    <span class="text-zinc-500">{{ __('Names kept at hand in this browser:') }}</span>
                    @foreach($this->myMembers as $member)
                        <span wire:key="mine-{{ $member->id }}" class="inline-flex items-center gap-1 rounded-md border border-zinc-200 py-0.5 pl-2 pr-1 dark:border-zinc-700">
                            {{ $member->name }}
                            <button
                                type="button"
                                wire:click="forget({{ $member->id }})"
                                class="p-0.5 text-zinc-400 hover:text-red-500"
                                title="{{ __('Do not offer this name here') }}"
                                aria-label="{{ __('Do not offer :name here', ['name' => $member->name]) }}"
                            >
                                <flux:icon name="x-mark" variant="micro" />
                            </button>
                        </span>
                    @endforeach
                </div>
            @endif
        </flux:card>

        @if($this->pastCount > 0)
            <div class="flex justify-end">
                <flux:switch wire:model.live="showPast" :label="__('Show past dates (:count)', ['count' => $this->pastCount])" align="left" />
            </div>
        @endif

        @forelse($this->events as $event)
            @php
                $byMember = $event->attendances->keyBy('season_member_id');
                $byStatus = $event->attendances->sortBy('member.name')->groupBy(fn ($attendance) => $attendance->status->value);
            @endphp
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
                        @if($eventId === null)
                            <a href="{{ route('season.loan.event', ['token' => $loanToken, 'event' => $event->id]) }}" wire:navigate class="hover:underline">{{ $event->name }}</a>
                        @else
                            {{ $event->name }}
                        @endif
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
                    @if($event->attendances->isEmpty())
                        <flux:text class="text-sm">{{ __('Nobody has written here yet.') }}</flux:text>
                    @else
                        <div class="space-y-1.5 text-sm">
                            @foreach(\App\Enums\AttendanceStatus::cases() as $status)
                                @if($byStatus->has($status->value))
                                    <div wire:key="board-{{ $event->id }}-{{ $status->value }}" class="flex flex-wrap items-center gap-1.5">
                                        <flux:badge size="sm" :color="$status->color()" :icon="$status->icon()">
                                            {{ $status->label() }}: {{ $byStatus->get($status->value)->count() }}
                                        </flux:badge>
                                        @foreach($byStatus->get($status->value) as $attendance)
                                            <span wire:key="said-{{ $attendance->id }}" class="rounded-md bg-zinc-100 px-2 py-0.5 dark:bg-zinc-700/60">
                                                {{ $attendance->member->name }}@if($attendance->note)<span class="text-zinc-500 dark:text-zinc-400"> – {{ $attendance->note }}</span>@endif
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    @foreach($this->myMembers as $member)
                        @php($mine = $byMember->get($member->id))
                        <div
                            wire:key="answer-{{ $event->id }}-{{ $member->id }}"
                            x-data="{ noting: false }"
                            class="space-y-2"
                        >
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                                <span class="min-w-24 text-sm font-medium">{{ $member->name }}</span>
                                <div class="flex gap-1" role="group" aria-label="{{ __('Answer of :name', ['name' => $member->name]) }}">
                                    @foreach(\App\Enums\AttendanceStatus::cases() as $status)
                                        <button
                                            type="button"
                                            wire:key="answer-{{ $event->id }}-{{ $member->id }}-{{ $status->value }}"
                                            wire:click="respond({{ $event->id }}, {{ $member->id }}, '{{ $status->value }}')"
                                            aria-pressed="{{ $mine?->status === $status ? 'true' : 'false' }}"
                                            @class([
                                                'inline-flex items-center gap-1 rounded-md border px-2.5 py-1.5 text-sm transition',
                                                'border-green-500 bg-green-600 text-white' => $mine?->status === $status && $status === \App\Enums\AttendanceStatus::Yes,
                                                'border-amber-500 bg-amber-500 text-white' => $mine?->status === $status && $status === \App\Enums\AttendanceStatus::Maybe,
                                                'border-red-500 bg-red-600 text-white' => $mine?->status === $status && $status === \App\Enums\AttendanceStatus::No,
                                                'border-zinc-200 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-700/50' => $mine?->status !== $status,
                                            ])
                                        >
                                            <flux:icon :name="$status->icon()" variant="micro" />
                                            {{ $status->label() }}
                                        </button>
                                    @endforeach
                                    @if($mine)
                                        <flux:button
                                            size="sm"
                                            variant="ghost"
                                            icon="chat-bubble-left-ellipsis"
                                            x-on:click="noting = ! noting"
                                            x-bind:aria-expanded="noting"
                                            :title="__('Note')"
                                            :aria-label="__('Note')"
                                        />
                                    @endif
                                </div>
                            </div>
                            @if($mine)
                                <div x-show="noting" x-cloak>
                                    <flux:input
                                        size="sm"
                                        maxlength="140"
                                        :value="$mine->note"
                                        :placeholder="__('e.g. I will be 10 minutes late')"
                                        :aria-label="__('Note')"
                                        x-on:change="$wire.annotate({{ $event->id }}, {{ $member->id }}, $event.target.value); noting = false"
                                    />
                                </div>
                            @endif
                        </div>
                    @endforeach

                    @if($loggingEventId === $event->id)
                        @php($unheard = $this->members->reject(fn ($member) => $byMember->has($member->id) || in_array($member->id, $memberIds, true)))
                        <form
                            wire:key="log-{{ $event->id }}"
                            wire:submit="log('yes')"
                            class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700"
                        >
                            <flux:input
                                wire:model="logName"
                                maxlength="60"
                                autocomplete="off"
                                :label="__('Who is it about?')"
                                :placeholder="$this->myMembers->isEmpty() ? __('Your name, or someone else\'s') : __('Name')"
                            />

                            @if($unheard->isNotEmpty())
                                <div class="space-y-1.5">
                                    <flux:text class="text-xs">{{ __('Not heard from yet — tap a name:') }}</flux:text>
                                    <div class="flex max-h-40 flex-wrap gap-1.5 overflow-y-auto">
                                        @foreach($unheard as $member)
                                            <button
                                                type="button"
                                                wire:key="unheard-{{ $event->id }}-{{ $member->id }}"
                                                data-name="{{ $member->name }}"
                                                x-show="$el.dataset.name.toLowerCase().includes(($wire.logName ?? '').trim().toLowerCase())"
                                                x-on:click="$wire.logName = $el.dataset.name"
                                                class="rounded-md border border-zinc-200 px-2 py-1 text-sm hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-700/50"
                                            >
                                                {{ $member->name }}
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            <flux:input
                                wire:model="logNote"
                                size="sm"
                                maxlength="140"
                                autocomplete="off"
                                :aria-label="__('Note')"
                                :placeholder="__('Anything to add? (optional)')"
                            />
                            <flux:error name="logNote" />

                            <div class="flex flex-wrap gap-2">
                                @foreach(\App\Enums\AttendanceStatus::cases() as $status)
                                    @if($status === \App\Enums\AttendanceStatus::Yes)
                                        <flux:button type="submit" size="sm" variant="primary" :icon="$status->icon()">{{ $status->label() }}</flux:button>
                                    @else
                                        <flux:button size="sm" :icon="$status->icon()" wire:click="log('{{ $status->value }}')">{{ $status->label() }}</flux:button>
                                    @endif
                                @endforeach
                                <flux:button size="sm" variant="ghost" class="ml-auto" wire:click="closeLog">{{ __('Cancel') }}</flux:button>
                            </div>
                        </form>
                    @else
                        <flux:button
                            size="sm"
                            :variant="$this->myMembers->isEmpty() ? 'primary' : 'ghost'"
                            icon="plus"
                            wire:key="open-log-{{ $event->id }}"
                            wire:click="openLog({{ $event->id }})"
                        >
                            {{ $this->myMembers->isEmpty() ? __('Write a name') : __('Someone else') }}
                        </flux:button>
                    @endif
                </div>
            </flux:card>
        @empty
            <flux:callout variant="secondary" icon="calendar-days" class="border-dashed">
                <flux:callout.text>{{ __('There are no upcoming dates in this season yet.') }}</flux:callout.text>
            </flux:callout>
        @endforelse
    </div>
</div>
