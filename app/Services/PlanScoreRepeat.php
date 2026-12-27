<?php

namespace App\Services;

use App\Contracts\PlanDocument;
use App\Contracts\PlanEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Put a score a document already holds into it once more.
 *
 * The antiphon comes back after the psalm. So the copy is set behind whatever is
 * sung next (PlanOutline::repeatPlace()), with everything that was set up on the
 * row it repeats: its file, its sections, its sizes, its skipped slides.
 *
 * A music's rows stand together in the tree, so a copy that has to stand behind
 * another music cannot stay under its own. There it becomes a music of the
 * document's own — in the same slot, or between slots — which is a thing the
 * arrows can already move and the plan never hears about.
 */
class PlanScoreRepeat
{
    public function __construct(
        private readonly MusicPlanScoreListService $scores,
        private readonly PlanOutline $outline,
        private readonly PlanOrder $order,
    ) {}

    /**
     * @return bool whether a row was added — false for words, for a row of some
     *              other document, and for a score the viewer can no longer read
     */
    public function repeat(PlanDocument $document, ?User $viewer, int $entryId): bool
    {
        $entry = $document->entries()->find($entryId);

        if (! $entry instanceof PlanEntry || ! $entry instanceof Model || $entry->score_id === null) {
            return false;
        }

        if ($this->scores->sourcesFor([$entry->score_id], $viewer)->isEmpty()) {
            return false;
        }

        $tree = $this->order->outlineOf($document);
        $place = $this->outline->repeatPlace($tree, $entryId);

        if ($place === null) {
            return false;
        }

        DB::transaction(function () use ($document, $entry, $tree, $place): void {
            // How a row meets the one above it is about where it stands, and the
            // copy stands somewhere else.
            $copy = $entry->replicate(['joins_previous', 'start_on_new_page']);
            $copy->setAttribute('sequence', (int) $document->entries()->max('sequence') + 1);

            if ($place['leavesContainer']) {
                $musicId = $entry->addedMusic?->music_id ?? $entry->assignment?->music_id;

                $copy->setAttribute('music_plan_slot_assignment_id', null);
                $copy->setAttribute('music_plan_slot_plan_id', $place['slotPlanId']);
                $copy->setAttribute('added_music_id', $musicId === null ? null : $document->addedMusics()->create([
                    'music_id' => $musicId,
                    'music_plan_slot_plan_id' => $place['slotPlanId'],
                    'sequence' => $place['at'],
                ])->getKey());
            }

            $copy->save();

            $this->order->insert($document, $tree, $copy->getKey(), $place['at']);
        });

        return true;
    }
}
