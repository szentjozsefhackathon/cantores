<?php

use App\Livewire\Pages\BookletEditor;
use App\Livewire\Pages\ProjectionEditor;
use App\Models\Booklet;
use App\Models\BookletScore;
use App\Models\Music;
use App\Models\MusicPlan;
use App\Models\MusicPlanSlot;
use App\Models\MusicPlanSlotAssignment;
use App\Models\MusicPlanSlotPlan;
use App\Models\Projection;
use App\Models\ProjectionSlide;
use App\Models\Score;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

/*
 * Vespers: the antiphon, the psalm, and the antiphon again. The same score
 * stands in a booklet or a deck more than once, and the second time it stands
 * behind what is sung in between.
 */

/**
 * A document holding one row for each piece. Every inner list is a slot, and
 * every title in it a music with one score.
 *
 * @param  list<list<string>>  $slots
 * @return array{0: Booklet|Projection, 1: array<string, BookletScore|ProjectionSlide>} the rows, keyed by title
 */
function vespers(string $document, User $user, array $slots): array
{
    $plan = MusicPlan::factory()->create(['user_id' => $user->id]);
    $made = $document::factory()->create(['user_id' => $user->id, 'music_plan_id' => $plan->id]);
    $rows = [];

    foreach ($slots as $position => $titles) {
        $slot = MusicPlanSlotPlan::factory()->create([
            'music_plan_id' => $plan->id,
            'music_plan_slot_id' => MusicPlanSlot::factory()->create()->id,
            'sequence' => $position + 1,
        ]);

        foreach ($titles as $order => $title) {
            $music = Music::factory()->create(['user_id' => $user->id, 'title' => $title]);
            $assignment = MusicPlanSlotAssignment::factory()->create([
                'music_plan_slot_plan_id' => $slot->id,
                'music_id' => $music->id,
                'music_sequence' => $order + 1,
            ]);

            $rows[$title] = $made->entries()->create([
                'score_id' => Score::factory()->abc()->create(['user_id' => $user->id, 'music_id' => $music->id])->id,
                'music_plan_slot_assignment_id' => $assignment->id,
                'music_plan_slot_plan_id' => $slot->id,
                'sequence' => count($rows),
            ]);
        }
    }

    return [$made, $rows];
}

function repeatIn(Booklet|Projection $document, int $entryId): void
{
    $document instanceof Booklet
        ? Livewire::test(BookletEditor::class, ['booklet' => $document])->call('repeatEntry', $entryId)->assertOk()
        : Livewire::test(ProjectionEditor::class, ['projection' => $document])->call('repeatEntry', $entryId)->assertOk();
}

/**
 * @return list<string> the music of each row, in the order it is sung
 */
function sungIn(Booklet|Projection $document): array
{
    return $document->entries()->get()->map(fn ($entry): string => $entry->score->music->title)->all();
}

dataset('documents', ['booklet' => Booklet::class, 'projection' => Projection::class]);

it('brings the antiphon back after a psalm in the next slot', function (string $document) {
    $user = User::factory()->create();
    [$made, $rows] = vespers($document, $user, [['Antiphon'], ['Psalm'], ['Hymn']]);
    actingAs($user);

    repeatIn($made, $rows['Antiphon']->id);

    expect(sungIn($made))->toBe(['Antiphon', 'Psalm', 'Antiphon', 'Hymn']);

    $music = $made->addedMusics()->sole();

    expect($music->music_plan_slot_plan_id)->toBeNull();

    // Opening the editor again squares the order up with the tree, and must
    // leave the repeat where it was put.
    repeatIn($made, $music->entries()->sole()->id);

    expect(sungIn($made))->toBe(['Antiphon', 'Psalm', 'Antiphon', 'Hymn', 'Antiphon']);
})->with('documents');

it('keeps the repeat in the slot when the psalm is sung in the same one', function (string $document) {
    $user = User::factory()->create();
    [$made, $rows] = vespers($document, $user, [['Antiphon', 'Psalm'], ['Hymn']]);
    actingAs($user);

    repeatIn($made, $rows['Antiphon']->id);

    expect(sungIn($made))->toBe(['Antiphon', 'Psalm', 'Antiphon', 'Hymn'])
        ->and($made->addedMusics()->sole()->music_plan_slot_plan_id)->toBe($rows['Antiphon']->music_plan_slot_plan_id);
})->with('documents');

it('repeats a row under its own music when nothing is sung after it', function (string $document) {
    $user = User::factory()->create();
    [$made, $rows] = vespers($document, $user, [['Antiphon']]);
    actingAs($user);

    repeatIn($made, $rows['Antiphon']->id);

    expect($made->entries()->pluck('music_plan_slot_assignment_id')->all())
        ->toBe(array_fill(0, 2, $rows['Antiphon']->music_plan_slot_assignment_id))
        ->and($made->addedMusics()->count())->toBe(0);
})->with('documents');

it('repeats a row behind the other score of the same music', function (string $document) {
    $user = User::factory()->create();
    [$made, $rows] = vespers($document, $user, [['Antiphon'], ['Hymn']]);
    $psalm = $made->entries()->create([
        ...$rows['Antiphon']->only(['music_plan_slot_assignment_id', 'music_plan_slot_plan_id']),
        'score_id' => Score::factory()->abc()->create(['user_id' => $user->id, 'music_id' => $rows['Antiphon']->score->music_id])->id,
        'sequence' => 1,
    ]);
    $rows['Hymn']->update(['sequence' => 2]);
    actingAs($user);

    repeatIn($made, $rows['Antiphon']->id);

    expect($made->entries()->pluck('score_id')->all())
        ->toBe([$rows['Antiphon']->score_id, $psalm->score_id, $rows['Antiphon']->score_id, $rows['Hymn']->score_id]);
})->with('documents');

it('carries what was set up on the row, but not how it met the row above', function () {
    $user = User::factory()->create();
    [$booklet, $rows] = vespers(Booklet::class, $user, [['Antiphon'], ['Psalm']]);
    $rows['Antiphon']->update(['sections' => [1], 'show_variation' => true, 'start_on_new_page' => true]);
    actingAs($user);

    repeatIn($booklet, $rows['Antiphon']->id);

    $copy = $booklet->entries()->get()->last();

    expect($copy->sections)->toBe([1])
        ->and($copy->show_variation)->toBeTrue()
        ->and($copy->start_on_new_page)->toBeFalse()
        ->and($copy->joins_previous)->toBeFalse();
});

it('does not repeat a score its owner no longer lets the viewer read, nor another document\'s row', function () {
    $user = User::factory()->create();
    [$projection, $rows] = vespers(Projection::class, $user, [['Antiphon'], ['Psalm']]);
    [, $others] = vespers(Projection::class, User::factory()->create(), [['Antiphon']]);
    $rows['Antiphon']->update(['score_id' => $others['Antiphon']->score_id]);
    actingAs($user);

    repeatIn($projection, $rows['Antiphon']->id);
    repeatIn($projection, $others['Antiphon']->id);

    expect($projection->entries()->count())->toBe(2);
});

it('takes the row that was pointed at out from the remote, not the first of its score', function () {
    $user = User::factory()->create();
    [$projection, $rows] = vespers(Projection::class, $user, [['Antiphon']]);
    actingAs($user);
    repeatIn($projection, $rows['Antiphon']->id);

    $copy = $projection->entries()->get()->last();
    $remove = fn () => postJson(route('projections.score-toggle', ['projection' => $projection]), [
        'scoreId' => $copy->score_id,
        'assignmentId' => $copy->music_plan_slot_assignment_id,
        'entryId' => $copy->id,
    ])->assertOk();

    $remove();
    expect($projection->entries()->pluck('id')->all())->toBe([$rows['Antiphon']->id]);

    // A second tap on a row already gone must not take the other, or add one.
    $remove();
    expect($projection->entries()->pluck('id')->all())->toBe([$rows['Antiphon']->id]);
});
