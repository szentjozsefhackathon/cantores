<?php

namespace App\Services;

use App\Enums\DirektoriumProcessingStatus;
use App\Models\DirektoriumEdition;
use App\Models\DirektoriumEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Loads the entries.json written by `direktorium:assemble` into an edition.
 *
 * Days in the file are inserted or replaced. Days of the edition that fall between the first and
 * last date of the file but are missing from it are deleted, so re-importing a shorter page range
 * (say, the days around Easter) only touches that stretch of the calendar.
 */
class DirektoriumEntryImporter
{
    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ValidationException
     */
    public function import(DirektoriumEdition $edition, array $payload, string $field = 'entriesFile'): int
    {
        $validated = Validator::make($payload, [
            'year' => ['required', 'integer', 'in:'.$edition->year],
            'total_pages' => ['required', 'integer', 'min:1'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.entry_date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'entries.*.markdown_text' => ['required', 'string'],
            'entries.*.pdf_page_start' => ['nullable', 'integer'],
            'entries.*.pdf_page_end' => ['nullable', 'integer'],
        ], [
            'year.in' => "A fájl nem a(z) {$edition->year}. évi kiadáshoz készült.",
        ])->errors();

        if ($validated->isNotEmpty()) {
            throw ValidationException::withMessages([$field => $validated->first()]);
        }

        $now = now()->toDateTimeString();
        $rows = array_map(fn (array $entry): array => [
            'direktorium_edition_id' => $edition->id,
            'entry_date' => $entry['entry_date'],
            'markdown_text' => $entry['markdown_text'],
            'pdf_page_start' => $entry['pdf_page_start'] ?? null,
            'pdf_page_end' => $entry['pdf_page_end'] ?? null,
            'raw_ai_response' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $payload['entries']);

        $dates = array_column($rows, 'entry_date');

        DB::transaction(function () use ($edition, $rows, $dates, $payload): void {
            $edition->entries()
                ->whereBetween('entry_date', [min($dates), max($dates)])
                ->whereNotIn('entry_date', $dates)
                ->delete();

            DirektoriumEntry::upsert(
                $rows,
                uniqueBy: ['direktorium_edition_id', 'entry_date'],
                update: ['markdown_text', 'pdf_page_start', 'pdf_page_end', 'raw_ai_response', 'updated_at'],
            );

            $edition->update([
                'total_pages' => $payload['total_pages'],
                'processed_pages' => $payload['total_pages'],
                'processing_status' => DirektoriumProcessingStatus::Completed,
                'processing_error' => null,
                'processing_completed_at' => now(),
            ]);
        });

        return count($rows);
    }
}
