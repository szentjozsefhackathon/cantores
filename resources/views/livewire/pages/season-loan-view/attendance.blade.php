{{-- Who is coming to one date, and the ways of writing a name there. --}}
@php
    $byMember = $event->attendances->keyBy('season_member_id');
    $byStatus = $event->attendances->sortBy('member.name')->groupBy(fn ($attendance) => $attendance->status->value);
@endphp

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
