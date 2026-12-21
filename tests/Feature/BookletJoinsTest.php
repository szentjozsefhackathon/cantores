<?php

use App\Livewire\Booklet\EntryRow;
use App\Livewire\Pages\BookletEditor;
use App\Livewire\Pages\BookletLoanView;
use App\Models\Booklet;
use App\Models\BookletScore;
use App\Models\Loan;
use App\Models\Score;
use App\Models\User;
use App\Services\BookletRenderPayload;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Rows that are printed as part of the row above them.
 *
 * The browser does the setting close; what is decided here is which rows are
 * joined — by the switch, by being written under a score, and by whatever is
 * moved or taken out around them afterwards.
 */
beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->booklet = Booklet::factory()->create(['user_id' => $this->owner->id]);

    actingAs($this->owner);
});

function joinableScore(Booklet $booklet, int $sequence, array $attributes = []): BookletScore
{
    return BookletScore::factory()->for($booklet)->create([
        'score_id' => Score::factory()->abc()->create(['user_id' => $booklet->user_id])->id,
        'sequence' => $sequence,
        ...$attributes,
    ]);
}

function joinedText(Booklet $booklet, int $sequence, string $text = 'Mind'): BookletScore
{
    return BookletScore::factory()->for($booklet)->text($text)->create([
        'sequence' => $sequence,
        'joins_previous' => true,
    ]);
}

/** @return array<int, bool> whether each row is joined, in printed order */
function joinsOf(Booklet $booklet): array
{
    return $booklet->entries()->pluck('joins_previous', 'id')->all();
}

it('joins words written under a score to it', function () {
    $score = joinableScore($this->booklet, 0);

    Livewire::test(BookletEditor::class, ['booklet' => $this->booklet])
        ->call('addText', null, null, $score->id);

    expect(array_values(joinsOf($this->booklet)))->toBe([false, true]);
});

it('leaves words written under other words on their own', function () {
    $words = BookletScore::factory()->for($this->booklet)->text()->create();

    Livewire::test(BookletEditor::class, ['booklet' => $this->booklet])
        ->call('addText', null, null, $words->id);

    expect(array_values(joinsOf($this->booklet)))->toBe([false, false]);
});

it('lets a row either join the one above it or start a new page, never both', function () {
    $entry = joinableScore($this->booklet, 0, ['start_on_new_page' => true]);

    $row = Livewire::test(EntryRow::class, ['entry' => $entry])
        ->call('toggleJoinsPrevious')
        ->assertDispatched('booklet-entry-changed');

    expect($entry->refresh())
        ->joins_previous->toBeTrue()
        ->start_on_new_page->toBeFalse();

    $row->call('toggleStartOnNewPage');

    expect($entry->refresh())
        ->joins_previous->toBeFalse()
        ->start_on_new_page->toBeTrue();
});

it('forbids a stranger to join rows of someone elses booklet', function () {
    $entry = joinableScore($this->booklet, 0);

    actingAs(User::factory()->create());

    Livewire::test(EntryRow::class, ['entry' => $entry])
        ->call('toggleJoinsPrevious')
        ->assertForbidden();

    expect($entry->refresh()->joins_previous)->toBeFalse();
});

it('keeps words with their score when they are moved above it', function () {
    $before = joinableScore($this->booklet, 0);
    $score = joinableScore($this->booklet, 1, ['start_on_new_page' => true]);
    $words = joinedText($this->booklet, 2);

    Livewire::test(BookletEditor::class, ['booklet' => $this->booklet])
        ->call('move', $words->id, -1)
        ->assertDispatched("booklet-entry-joins-changed.{$score->id}")
        ->assertDispatched("booklet-entry-joins-changed.{$words->id}");

    expect(joinsOf($this->booklet))->toBe([$before->id => false, $words->id => false, $score->id => true])
        ->and($words->refresh()->start_on_new_page)->toBeTrue()
        ->and($score->refresh()->start_on_new_page)->toBeFalse();
});

it('lets go of words moved away from their score', function () {
    $score = joinableScore($this->booklet, 0);
    $words = joinedText($this->booklet, 1);
    $after = joinableScore($this->booklet, 2);

    Livewire::test(BookletEditor::class, ['booklet' => $this->booklet])
        ->call('move', $words->id, 1);

    expect(joinsOf($this->booklet))->toBe([$score->id => false, $after->id => false, $words->id => false]);
});

it('does not join words to the score before when their own is taken out', function () {
    $before = joinableScore($this->booklet, 0);
    $score = joinableScore($this->booklet, 1);
    $first = joinedText($this->booklet, 2);
    $second = joinedText($this->booklet, 3);

    Livewire::test(BookletEditor::class, ['booklet' => $this->booklet])
        ->call('removeEntry', $score->id);

    expect(joinsOf($this->booklet))->toBe([$before->id => false, $first->id => false, $second->id => true]);
});

it('copies the joins when the booklet is duplicated', function () {
    joinableScore($this->booklet, 0);
    joinedText($this->booklet, 1);

    expect(array_values(joinsOf($this->booklet->duplicate())))->toBe([false, true]);
});

it('prints a row on its own when the one it joins is not drawn', function () {
    $stranger = User::factory()->create();
    joinableScore($this->booklet, 0);
    joinableScore($this->booklet, 1, ['score_id' => Score::factory()->abc()->create(['user_id' => $stranger->id])->id]);
    joinedText($this->booklet, 2);
    joinedText($this->booklet, 3);

    $entries = app(BookletRenderPayload::class)->for($this->booklet, $this->owner)['entries'];

    expect(array_column($entries, 'joinsPrevious'))->toBe([false, false, true]);
});

it('puts joined rows on one card for the reader', function () {
    passHumanCheck();
    joinableScore($this->booklet, 0);
    joinedText($this->booklet, 1);
    joinableScore($this->booklet, 2);
    $loan = Loan::factory()->of($this->booklet)->create();

    $html = Livewire::test(BookletLoanView::class, ['token' => $loan->token])->html();

    expect(substr_count($html, 'data-reader-card'))->toBe(2)
        ->and(substr_count($html, 'data-reader-sheet'))->toBe(3);
});
