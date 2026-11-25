<?php

use App\Enums\DirektoriumProcessingStatus;
use App\Livewire\Pages\Admin\DirektoriumEditions;
use App\Models\DirektoriumEdition;
use App\Models\DirektoriumEntry;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/direktorium-offline')));

function offlineWorkDirectory(): string
{
    $directory = storage_path('framework/testing/direktorium-offline/'.uniqid());
    File::ensureDirectoryExists($directory);

    return $directory;
}

/**
 * @param  array<int, string>  $pages
 */
function writeMarkerMarkdown(string $path, array $pages): void
{
    $markdown = '';
    foreach ($pages as $number => $content) {
        $markdown .= "\n\n{{$number}}".str_repeat('-', 48)."\n\n{$content}";
    }

    File::put($path, $markdown);
}

function pendingEdition(int $year = 2026): DirektoriumEdition
{
    return DirektoriumEdition::create([
        'year' => $year,
        'original_filename' => 'direktorium.md',
        'file_path' => "direktorium/{$year}/direktorium.md",
        'processing_status' => DirektoriumProcessingStatus::Pending,
        'is_current' => false,
    ]);
}

function directoriumAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']));

    return $admin;
}

test('prepare writes one prompt per overlapping page batch', function () {
    $directory = offlineWorkDirectory();
    writeMarkerMarkdown("{$directory}/input.md", array_fill_keys(range(1, 12), 'page text'));

    $this->artisan('direktorium:prepare', [
        'markdown' => "{$directory}/input.md",
        'year' => 2026,
        '--start' => 2,
        '--dir' => $directory,
    ])->assertSuccessful();

    $manifest = json_decode(File::get("{$directory}/manifest.json"), true);

    expect($manifest['batches'])->toBe(['batch-002-006', 'batch-006-010', 'batch-010-012'])
        ->and($manifest['total_pages'])->toBe(12)
        ->and(File::exists("{$directory}/batch-006-010.prompt.txt"))->toBeTrue();
});

test('prepare keeps the last day only in the batch that ends the document', function () {
    $directory = offlineWorkDirectory();
    writeMarkerMarkdown("{$directory}/input.md", array_fill_keys(range(1, 8), 'page text'));

    $this->artisan('direktorium:prepare', [
        'markdown' => "{$directory}/input.md", 'year' => 2026, '--start' => 1, '--dir' => $directory,
    ])->assertSuccessful();

    expect(File::get("{$directory}/batch-001-005.prompt.txt"))->toContain('skip that trailing fragment')
        ->and(File::get("{$directory}/batch-005-008.prompt.txt"))->toContain('END of the document')
        ->not->toContain('skip that trailing fragment');
});

test('prepare discards an answer whose prompt has changed', function () {
    $directory = offlineWorkDirectory();
    writeMarkerMarkdown("{$directory}/input.md", [1 => 'old text', 2 => 'more']);
    $arguments = ['markdown' => "{$directory}/input.md", 'year' => 2026, '--start' => 1, '--dir' => $directory];

    $this->artisan('direktorium:prepare', $arguments)->assertSuccessful();
    File::put("{$directory}/batch-001-002.response.txt", '[]');

    $this->artisan('direktorium:prepare', $arguments)->assertSuccessful();
    expect(File::exists("{$directory}/batch-001-002.response.txt"))->toBeTrue();

    writeMarkerMarkdown("{$directory}/input.md", [1 => 'corrected text', 2 => 'more']);
    $this->artisan('direktorium:prepare', $arguments)->assertSuccessful();
    expect(File::exists("{$directory}/batch-001-002.response.txt"))->toBeFalse();
});

test('assemble merges answers with later batches winning and resolves pdf pages', function () {
    $directory = offlineWorkDirectory();
    writeMarkerMarkdown("{$directory}/input.md", [
        1 => "**1. HÉ** first day\n\n**2. KE** second day begins with an opening line long enough to match",
        2 => 'second day continues on the next page with a closing line long enough',
        3 => '**3. SZE** third day',
    ]);
    $this->artisan('direktorium:prepare', [
        'markdown' => "{$directory}/input.md", 'year' => 2026, '--start' => 1, '--end' => 3, '--dir' => $directory,
    ])->assertSuccessful();

    File::put("{$directory}/batch-001-003.response.txt", "Here you go:\n```json\n".json_encode([
        ['entry_date' => '2026-06-01', 'markdown_text' => '**1. HÉ** first day'],
        ['entry_date' => '2026-06-02', 'markdown_text' => "**2. KE** second day begins with an opening line long enough to match\n\nsecond day continues on the next page with a closing line long enough"],
        ['entry_date' => 'not a date', 'markdown_text' => 'ignored'],
        ['entry_date' => '2026-06-03', 'markdown_text' => 'stale guess'],
        ['entry_date' => '2026-06-03', 'markdown_text' => '**3. SZE** third day'],
    ])."\n```");

    $this->artisan('direktorium:assemble', ['dir' => $directory])->assertSuccessful();

    $output = json_decode(File::get("{$directory}/entries.json"), true);

    expect($output['year'])->toBe(2026)
        ->and($output['entries'])->toBe([
            ['entry_date' => '2026-06-01', 'markdown_text' => '**1. HÉ** first day', 'pdf_page_start' => 1, 'pdf_page_end' => null],
            ['entry_date' => '2026-06-02', 'markdown_text' => "**2. KE** second day begins with an opening line long enough to match\n\nsecond day continues on the next page with a closing line long enough", 'pdf_page_start' => 1, 'pdf_page_end' => 2],
            ['entry_date' => '2026-06-03', 'markdown_text' => '**3. SZE** third day', 'pdf_page_start' => 3, 'pdf_page_end' => null],
        ]);
});

test('assemble refuses to write entries while an answer is missing or invalid', function () {
    $directory = offlineWorkDirectory();
    writeMarkerMarkdown("{$directory}/input.md", array_fill_keys(range(1, 8), 'page'));
    $this->artisan('direktorium:prepare', [
        'markdown' => "{$directory}/input.md", 'year' => 2026, '--start' => 1, '--dir' => $directory,
    ])->assertSuccessful();

    File::put("{$directory}/batch-001-005.response.txt", '[]');
    File::put("{$directory}/batch-005-008.response.txt", 'Sorry, I cannot help with that.');

    $this->artisan('direktorium:assemble', ['dir' => $directory])
        ->expectsOutputToContain('batch-005-008')
        ->assertFailed();

    expect(File::exists("{$directory}/entries.json"))->toBeFalse();
});

test('admin import replaces days within the imported date range only', function () {
    $edition = pendingEdition();
    $outside = DirektoriumEntry::create(['direktorium_edition_id' => $edition->id, 'entry_date' => '2026-03-01', 'markdown_text' => 'outside range']);
    $replaced = DirektoriumEntry::create(['direktorium_edition_id' => $edition->id, 'entry_date' => '2026-04-05', 'markdown_text' => 'old easter']);
    $dropped = DirektoriumEntry::create(['direktorium_edition_id' => $edition->id, 'entry_date' => '2026-04-06', 'markdown_text' => 'wrong extra day']);

    $file = UploadedFile::fake()->createWithContent('entries.json', json_encode([
        'year' => 2026,
        'page_start' => 90,
        'page_end' => 92,
        'total_pages' => 183,
        'entries' => [
            ['entry_date' => '2026-04-04', 'markdown_text' => 'holy saturday', 'pdf_page_start' => 90, 'pdf_page_end' => null],
            ['entry_date' => '2026-04-05', 'markdown_text' => 'easter sunday', 'pdf_page_start' => 91, 'pdf_page_end' => 92],
            ['entry_date' => '2026-04-07', 'markdown_text' => 'easter tuesday', 'pdf_page_start' => 92, 'pdf_page_end' => null],
        ],
    ]));

    Livewire::actingAs(directoriumAdmin())
        ->test(DirektoriumEditions::class)
        ->set('importEditionId', $edition->id)
        ->set('entriesFile', $file)
        ->call('importEntries')
        ->assertHasNoErrors()
        ->assertSet('importedCount', 3);

    expect($outside->fresh()->markdown_text)->toBe('outside range')
        ->and($replaced->fresh()->markdown_text)->toBe('easter sunday')
        ->and($replaced->fresh()->pdf_page_end)->toBe(92)
        ->and($dropped->fresh())->toBeNull()
        ->and($edition->entries()->count())->toBe(4)
        ->and($edition->fresh()->processing_status)->toBe(DirektoriumProcessingStatus::Completed)
        ->and($edition->fresh()->total_pages)->toBe(183);
});

test('admin import rejects a file made for another year', function () {
    $edition = pendingEdition(2026);

    $file = UploadedFile::fake()->createWithContent('entries.json', json_encode([
        'year' => 2025,
        'total_pages' => 180,
        'entries' => [['entry_date' => '2025-04-20', 'markdown_text' => 'easter']],
    ]));

    Livewire::actingAs(directoriumAdmin())
        ->test(DirektoriumEditions::class)
        ->set('importEditionId', $edition->id)
        ->set('entriesFile', $file)
        ->call('importEntries')
        ->assertHasErrors('entriesFile');

    expect($edition->entries()->count())->toBe(0)
        ->and($edition->fresh()->processing_status)->toBe(DirektoriumProcessingStatus::Pending);
});

test('non admin users cannot import direktorium entries', function () {
    $edition = pendingEdition();

    Livewire::actingAs(User::factory()->create())
        ->test(DirektoriumEditions::class)
        ->assertForbidden();

    expect($edition->entries()->count())->toBe(0);
});

test('admin direktorium page explains the offline claude code workflow', function () {
    pendingEdition();

    $this->actingAs(directoriumAdmin())
        ->get(route('admin.direktorium'))
        ->assertSuccessful()
        ->assertSee('direktorium-claude.sh')
        ->assertSee('Bejegyzések importálása');
});

test('admin import targets the newest edition unless another is chosen', function () {
    pendingEdition(2026);
    $newest = pendingEdition(2027);

    $file = UploadedFile::fake()->createWithContent('entries.json', json_encode([
        'year' => 2027,
        'total_pages' => 54,
        'entries' => [['entry_date' => '2026-11-29', 'markdown_text' => 'advent', 'pdf_page_start' => 27, 'pdf_page_end' => null]],
    ]));

    Livewire::actingAs(directoriumAdmin())
        ->test(DirektoriumEditions::class)
        ->assertSet('importEditionId', $newest->id)
        ->set('entriesFile', $file)
        ->call('importEntries')
        ->assertHasNoErrors();

    expect($newest->entries()->count())->toBe(1);
});
