<?php

namespace App\Livewire\Pages\Admin;

use App\Enums\DirektoriumProcessingStatus;
use App\Models\DirektoriumEdition;
use App\Services\DirektoriumEntryImporter;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;

class DirektoriumEditions extends Component
{
    use AuthorizesRequests;
    use WithFileUploads;

    #[Validate(['required', 'file', 'mimes:md,txt', 'max:20480'])]
    public $pdfFile = null;

    #[Validate(['nullable', 'url', 'max:500'])]
    public string $sourceUrl = '';

    public int $uploadYear;

    public ?int $importEditionId = null;

    public $entriesFile = null;

    public ?int $importedCount = null;

    public function mount(): void
    {
        $this->authorize('system.maintain');
        $this->uploadYear = now()->year;
        $this->importEditionId = DirektoriumEdition::query()->orderByDesc('year')->value('id');
    }

    public function uploadPdf(): void
    {
        $this->validate();

        $filename = $this->pdfFile->getClientOriginalName();
        $path = $this->pdfFile->storeAs(
            "direktorium/{$this->uploadYear}",
            $filename,
            'private'
        );

        DirektoriumEdition::create([
            'year' => $this->uploadYear,
            'original_filename' => $filename,
            'source_url' => $this->sourceUrl ?: null,
            'file_path' => $path,
            'processing_status' => DirektoriumProcessingStatus::Pending,
        ]);

        $this->pdfFile = null;
        $this->sourceUrl = '';
        $this->js('window.location.reload()');
    }

    public function importEntries(DirektoriumEntryImporter $importer): void
    {
        $this->authorize('system.maintain');

        $this->validate([
            'importEditionId' => ['required', 'integer', 'exists:direktorium_editions,id'],
            'entriesFile' => ['required', 'file', 'extensions:json', 'max:20480'],
        ], attributes: [
            'importEditionId' => 'kiadás',
            'entriesFile' => 'entries.json fájl',
        ]);

        $payload = json_decode(file_get_contents($this->entriesFile->getRealPath()), true);

        if (! is_array($payload)) {
            throw ValidationException::withMessages(['entriesFile' => 'A fájl nem érvényes JSON.']);
        }

        $count = $importer->import(DirektoriumEdition::findOrFail($this->importEditionId), $payload);

        $this->entriesFile = null;
        $this->importedCount = $count;
    }

    public function updateSourceUrl(int $editionId, string $url): void
    {
        $this->authorize('system.maintain');

        validator(['url' => $url], ['url' => ['nullable', 'url', 'max:500']])->validate();

        DirektoriumEdition::findOrFail($editionId)->update(['source_url' => $url ?: null]);
    }

    public function markAsCurrent(int $editionId): void
    {
        $this->authorize('system.maintain');

        DirektoriumEdition::findOrFail($editionId)->markAsCurrent();
    }

    public function delete(int $editionId): void
    {
        $this->authorize('system.maintain');

        $edition = DirektoriumEdition::findOrFail($editionId);

        Storage::disk('private')->delete($edition->file_path);
        $edition->entries()->delete();
        $edition->delete();
    }

    public function render(): View
    {
        return view('pages.admin.direktorium-editions', [
            'editions' => DirektoriumEdition::query()
                ->withCount('entries')
                ->orderByDesc('year')
                ->get(),
        ]);
    }
}
