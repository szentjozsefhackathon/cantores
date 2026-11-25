@php use App\Enums\DirektoriumProcessingStatus; @endphp
<x-pages::admin.layout :heading="__('Direktórium')" :subheading="__('Markdown feltöltés és napokra bontás Claude Code-dal')">
    <div class="space-y-8">
        <div class="flex justify-end">
            <flux:button variant="ghost" icon="table-cells" :href="route('admin.direktorium.entries')" wire:navigate>
                Bejegyzések böngészése
            </flux:button>
        </div>

        <flux:card class="space-y-4">
            <div class="space-y-1">
                <flux:heading size="md">Feldolgozási menetrend</flux:heading>
                <flux:text class="text-sm text-neutral-500">Minden új Direktórium kiadásnál ezt a sorrendet kövesd.</flux:text>
            </div>

            <ol class="list-decimal space-y-2 pl-5 text-sm text-zinc-700 dark:text-zinc-300">
                <li>Alakítsd át a PDF-et Markdownná a <code class="rounded bg-zinc-100 px-1.5 py-0.5 text-xs dark:bg-zinc-800">marker-pdf.sh</code> script segítségével.</li>
                <li>Töltsd fel a létrejött <code class="rounded bg-zinc-100 px-1.5 py-0.5 text-xs dark:bg-zinc-800">.md</code> fájlt az alábbi űrlapon (a kiadás ezzel jön létre).</li>
                <li>A saját gépeden bontsd napokra Claude Code-dal: <code class="rounded bg-zinc-100 px-1.5 py-0.5 text-xs dark:bg-zinc-800">./direktorium-claude.sh direktorium.md {év} [első oldal] [utolsó oldal]</code>. Először kisebb szakaszon próbáld ki.</li>
                <li>Töltsd fel a létrejött <code class="rounded bg-zinc-100 px-1.5 py-0.5 text-xs dark:bg-zinc-800">entries.json</code> fájlt a „Bejegyzések importálása” űrlapon.</li>
                <li>Ha egy szakasz félremegy (pl. a húsvéti napok körül), futtasd újra csak azt az oldaltartományt, és importáld újra: csak az abban szereplő napok közti bejegyzések cserélődnek.</li>
            </ol>
        </flux:card>

        {{-- Upload new edition --}}
        <flux:card class="space-y-4">
            <flux:heading size="md">Új kiadás feltöltése</flux:heading>

            <form wire:submit="uploadPdf" class="space-y-4">
                <div class="flex flex-wrap items-end gap-4">
                    <flux:field>
                        <flux:label>Év</flux:label>
                        <flux:input
                            type="number"
                            wire:model="uploadYear"
                            min="2020"
                            max="2035"
                            class="w-28" />
                        <flux:error name="uploadYear" />
                    </flux:field>

                    <flux:field>
                        <flux:label>Markdown fájl (max. 20 MB)</flux:label>
                        <flux:input
                            type="file"
                            wire:model="pdfFile"
                            accept=".md,.txt" />
                        <flux:error name="pdfFile" />
                    </flux:field>

                    <flux:field class="min-w-64">
                        <flux:label>Forrás URL (liturgia.hu)</flux:label>
                        <flux:input
                            type="url"
                            wire:model="sourceUrl"
                            placeholder="https://..." />
                        <flux:error name="sourceUrl" />
                    </flux:field>

                    <flux:button type="submit" variant="primary" icon="arrow-up-tray" wire:loading.attr="disabled">
                        <span wire:loading.remove>Feltöltés</span>
                        <span wire:loading>Feltöltés...</span>
                    </flux:button>
                </div>
            </form>
        </flux:card>

        {{-- Import entries generated offline with Claude Code --}}
        @if ($editions->isNotEmpty())
            <flux:card class="space-y-4">
                <flux:heading size="md">Bejegyzések importálása</flux:heading>

                <form wire:submit="importEntries" class="space-y-4">
                    <div class="flex flex-wrap items-end gap-4">
                        <flux:field>
                            <flux:label>Kiadás</flux:label>
                            <flux:select wire:model="importEditionId" placeholder="Válassz kiadást..." class="w-48">
                                @foreach ($editions as $edition)
                                    <flux:select.option value="{{ $edition->id }}">{{ $edition->year }}. évi kiadás</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="importEditionId" />
                        </flux:field>

                        <flux:field>
                            <flux:label>entries.json</flux:label>
                            <flux:input type="file" wire:model="entriesFile" accept=".json" />
                            <flux:error name="entriesFile" />
                        </flux:field>

                        <flux:button type="submit" variant="primary" icon="arrow-up-tray" wire:loading.attr="disabled">
                            <span wire:loading.remove wire:target="importEntries">Importálás</span>
                            <span wire:loading wire:target="importEntries">Importálás...</span>
                        </flux:button>
                    </div>

                    @if ($importedCount !== null)
                        <flux:text class="text-sm text-green-700 dark:text-green-400">{{ $importedCount }} nap importálva.</flux:text>
                    @endif
                </form>
            </flux:card>
        @endif

        {{-- Editions list --}}
        @if ($editions->isEmpty())
            <flux:callout color="zinc">
                <flux:callout.heading>Még nincs feltöltött kiadás</flux:callout.heading>
                <flux:callout.text>Töltsd fel a Direktórium PDF-jét a fenti űrlapon.</flux:callout.text>
            </flux:callout>
        @else
            <div class="space-y-4">
                @foreach ($editions as $edition)
                    @php
                        $statusColor = match($edition->processing_status) {
                            DirektoriumProcessingStatus::Completed => 'green',
                            DirektoriumProcessingStatus::Processing => 'blue',
                            DirektoriumProcessingStatus::Failed => 'red',
                            default => 'zinc',
                        };
                        $statusLabel = match($edition->processing_status) {
                            DirektoriumProcessingStatus::Completed => 'Kész',
                            DirektoriumProcessingStatus::Processing => 'Feldolgozás alatt...',
                            DirektoriumProcessingStatus::Failed => 'Hiba',
                            default => 'Importra vár',
                        };
                    @endphp

                    <flux:card class="space-y-3">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex items-center gap-2">
                                    <flux:heading size="md">{{ $edition->year }}. évi kiadás</flux:heading>
                                    @if ($edition->is_current)
                                        <flux:badge color="green" size="sm">Aktív</flux:badge>
                                    @endif
                                    <flux:badge color="{{ $statusColor }}" size="sm">{{ $statusLabel }}</flux:badge>
                                </div>
                                <flux:text class="text-sm text-neutral-500">{{ $edition->original_filename }}</flux:text>

                                <div class="flex items-center gap-2 mt-1"
                                     x-data="{ url: '{{ $edition->source_url }}' }">
                                    <flux:input
                                        type="url"
                                        x-model="url"
                                        x-on:change="$wire.updateSourceUrl({{ $edition->id }}, url)"
                                        placeholder="Forrás URL (liturgia.hu)..."
                                        class="text-sm" />
                                    <a x-show="url" x-bind:href="url" target="_blank" class="text-sm shrink-0 text-zinc-500 hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-200">
                                        <flux:icon name="arrow-top-right-on-square" class="h-4 w-4" />
                                    </a>
                                </div>

                                @if ($edition->processing_status === DirektoriumProcessingStatus::Completed)
                                    <flux:text class="text-sm">
                                        {{ $edition->entries_count }} bejegyzés · {{ $edition->total_pages }} oldal
                                        @if ($edition->processing_completed_at)
                                            · Feldolgozva: {{ $edition->processing_completed_at->format('Y. m. d. H:i') }}
                                        @endif
                                    </flux:text>
                                @endif

                                @if ($edition->processing_status === DirektoriumProcessingStatus::Failed && $edition->processing_error)
                                    <flux:text class="text-sm text-red-600 dark:text-red-400">
                                        Hiba: {{ Str::limit($edition->processing_error, 200) }}
                                    </flux:text>
                                @endif
                            </div>

                            <div class="flex flex-wrap gap-2">
                                @if (!$edition->is_current && $edition->processing_status === DirektoriumProcessingStatus::Completed)
                                    <flux:button
                                        wire:click="markAsCurrent({{ $edition->id }})"
                                        wire:confirm="Ezt jelölöd aktívnak? A többi kiadás inaktív lesz."
                                        variant="filled"
                                        size="sm"
                                        icon="check-circle">
                                        Beállítás aktívnak
                                    </flux:button>
                                @endif

                                @if ($edition->entries_count > 0)
                                    <flux:button
                                        variant="ghost"
                                        size="sm"
                                        icon="table-cells"
                                        :href="route('admin.direktorium.entries', ['editionFilter' => $edition->id])"
                                        wire:navigate>
                                        Bejegyzések
                                    </flux:button>
                                @endif

                                <flux:button
                                    wire:click="delete({{ $edition->id }})"
                                    wire:confirm="Törlöd ezt a kiadást? Ez visszafordíthatatlan, a bejegyzések és a PDF is törlődik."
                                    variant="danger"
                                    size="sm"
                                    icon="trash">
                                    Törlés
                                </flux:button>
                            </div>
                        </div>
                    </flux:card>
                @endforeach
            </div>
        @endif
    </div>
</x-pages::admin.layout>
