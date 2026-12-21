{{-- What the list is for, and the names this browser keeps at hand. --}}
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
