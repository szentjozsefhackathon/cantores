<?php

use App\Enums\DirektoriumProcessingStatus;
use App\Livewire\Pages\Admin\DirektoriumEntries;
use App\Models\DirektoriumEdition;
use App\Models\DirektoriumEntry;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

test('pdf page route requires authentication', function () {
    $edition = DirektoriumEdition::create([
        'year' => 2025,
        'original_filename' => 'direktorium-2025.pdf',
        'file_path' => 'direktorium/2025/direktorium-2025.pdf',
        'processing_status' => 'completed',
        'is_current' => true,
        'total_pages' => 180,
        'processed_pages' => 180,
    ]);

    $response = $this->get(route('direktorium.page', ['edition' => $edition->id, 'page' => 1]));

    $response->assertRedirect('/login');
});

test('edition progress percent calculates correctly', function () {
    $edition = new DirektoriumEdition;
    $edition->total_pages = 180;
    $edition->processed_pages = 90;

    expect($edition->processingProgressPercent())->toBe(50);
});

test('mark as current deactivates other editions', function () {
    $edition1 = DirektoriumEdition::create([
        'year' => 2024,
        'original_filename' => 'direktorium-2024.pdf',
        'file_path' => 'direktorium/2024/direktorium-2024.pdf',
        'processing_status' => 'completed',
        'is_current' => true,
        'total_pages' => 180,
        'processed_pages' => 180,
    ]);

    $edition2 = DirektoriumEdition::create([
        'year' => 2025,
        'original_filename' => 'direktorium-2025.pdf',
        'file_path' => 'direktorium/2025/direktorium-2025.pdf',
        'processing_status' => 'completed',
        'is_current' => false,
        'total_pages' => 180,
        'processed_pages' => 180,
    ]);

    $edition2->markAsCurrent();

    expect($edition1->fresh()->is_current)->toBeFalse()
        ->and($edition2->fresh()->is_current)->toBeTrue();
});

test('admin can browse direktorium entries in the admin table', function () {
    $admin = User::factory()->create();
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin->assignRole($adminRole);

    $edition = DirektoriumEdition::create([
        'year' => 2026,
        'original_filename' => 'direktorium-2026.md',
        'file_path' => 'direktorium/2026/direktorium-2026.md',
        'processing_status' => DirektoriumProcessingStatus::Completed,
        'is_current' => true,
        'total_pages' => 200,
        'processed_pages' => 200,
    ]);

    DirektoriumEntry::create([
        'direktorium_edition_id' => $edition->id,
        'entry_date' => '2026-03-19',
        'markdown_text' => '**SZENT JÓZSEF GY1 V0 — Ü**\n*fehér*\nOlv.: Mt 1,16',
        'pdf_page_start' => 77,
        'pdf_page_end' => 77,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.direktorium.entries'))
        ->assertSuccessful()
        ->assertSee('Direktórium bejegyzések')
        ->assertSee('SZENT JÓZSEF')
        ->assertSee('direktorium-2026.md');
});

test('direktorium entries admin page filters by selected edition', function () {
    $admin = User::factory()->create();
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin->assignRole($adminRole);

    $olderEdition = DirektoriumEdition::create([
        'year' => 2025,
        'original_filename' => 'direktorium-2025.md',
        'file_path' => 'direktorium/2025/direktorium-2025.md',
        'processing_status' => DirektoriumProcessingStatus::Completed,
        'is_current' => false,
        'total_pages' => 180,
        'processed_pages' => 180,
    ]);

    $currentEdition = DirektoriumEdition::create([
        'year' => 2026,
        'original_filename' => 'direktorium-2026.md',
        'file_path' => 'direktorium/2026/direktorium-2026.md',
        'processing_status' => DirektoriumProcessingStatus::Completed,
        'is_current' => true,
        'total_pages' => 200,
        'processed_pages' => 200,
    ]);

    DirektoriumEntry::create([
        'direktorium_edition_id' => $olderEdition->id,
        'entry_date' => '2025-12-24',
        'markdown_text' => '**OLDER ENTRY**\n*viola*',
    ]);

    DirektoriumEntry::create([
        'direktorium_edition_id' => $currentEdition->id,
        'entry_date' => '2026-01-06',
        'markdown_text' => '**CURRENT ENTRY**\n*fehér*',
    ]);

    Livewire::actingAs($admin)
        ->test(DirektoriumEntries::class)
        ->set('editionFilter', (string) $currentEdition->id)
        ->assertSee('CURRENT ENTRY')
        ->assertDontSee('OLDER ENTRY');
});

test('non admin users cannot access direktorium entries admin page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('admin.direktorium.entries'))
        ->assertForbidden();
});

test('direktorium modal reads each date from the edition that covers it', function () {
    $edition2026 = DirektoriumEdition::create([
        'year' => 2026,
        'original_filename' => 'direktorium-2026.md',
        'file_path' => 'direktorium/2026/direktorium-2026.md',
        'source_url' => 'https://example.test/DIR2026.pdf',
        'processing_status' => DirektoriumProcessingStatus::Completed,
        'is_current' => true,
    ]);
    $edition2027 = DirektoriumEdition::create([
        'year' => 2027,
        'original_filename' => 'direktorium-2027.md',
        'file_path' => 'direktorium/2027/direktorium-2027.md',
        'source_url' => 'https://example.test/DIR2027.pdf',
        'processing_status' => DirektoriumProcessingStatus::Completed,
        'is_current' => false,
    ]);

    DirektoriumEntry::create(['direktorium_edition_id' => $edition2026->id, 'entry_date' => '2026-11-28', 'markdown_text' => 'old edition saturday', 'pdf_page_start' => 170]);
    DirektoriumEntry::create(['direktorium_edition_id' => $edition2026->id, 'entry_date' => '2026-11-29', 'markdown_text' => 'old edition advent', 'pdf_page_start' => 171]);
    DirektoriumEntry::create(['direktorium_edition_id' => $edition2027->id, 'entry_date' => '2026-11-29', 'markdown_text' => 'new edition advent', 'pdf_page_start' => 20]);
    DirektoriumEntry::create(['direktorium_edition_id' => $edition2027->id, 'entry_date' => '2026-12-08', 'markdown_text' => 'new edition immaculate', 'pdf_page_start' => 24]);

    $modal = Livewire::test('direktorium-modal');

    $modal->call('open', '2026-11-28')
        ->assertSet('currentEditionId', $edition2026->id)
        ->assertSee('https://example.test/DIR2026.pdf#page=171', false);

    $modal->call('open', '2026-12-08')
        ->assertSet('currentEditionId', $edition2027->id)
        ->assertSee('new edition immaculate')
        ->assertSee('https://example.test/DIR2027.pdf#page=25', false);

    $modal->call('open', '2026-11-29')
        ->assertSee('old edition advent')
        ->assertDontSee('new edition advent');

    $modal->call('open', '2027-06-01')
        ->assertSee('Erre a napra nem találtunk bejegyzést');
});
