<?php

namespace App\Services;

use App\Models\Booklet;
use App\Models\BookletScore;

/**
 * Keeping joined rows together while the booklet is rearranged.
 *
 * A row says only that it joins the one above it, and what stands above it
 * changes with every move. Rows joined to each other form a run, and a row stays
 * joined only under a row of its own run: words moved from under a score to
 * above it still belong to that score, and words whose score was taken out do
 * not attach themselves to whatever hymn came before.
 */
class BookletJoins
{
    /**
     * Which run each row is in, to be read before the order is changed.
     *
     * @return array<int, int> the run's number, keyed by entry id
     */
    public function runs(Booklet $booklet): array
    {
        $runs = [];
        $run = 0;

        foreach ($booklet->entries()->get() as $entry) {
            if (! $entry->joins_previous) {
                $run++;
            }

            $runs[$entry->id] = $run;
        }

        return $runs;
    }

    /**
     * Square the joins up with the order the rows now stand in.
     *
     * A page break asked for by a row that is now inside its run moves to the
     * row opening it, so that the run still starts the page and is not split.
     *
     * @param  array<int, int>  $runs  what runs() said before the change
     * @return list<int> the rows that were changed
     */
    public function settle(Booklet $booklet, array $runs): array
    {
        $previous = null;
        $opening = null;
        $changed = [];

        foreach ($booklet->entries()->get() as $entry) {
            $entry->joins_previous = $previous instanceof BookletScore
                && isset($runs[$entry->id], $runs[$previous->id])
                && $runs[$entry->id] === $runs[$previous->id];

            if (! $entry->joins_previous) {
                $opening = $entry;
            } elseif ($entry->start_on_new_page) {
                $entry->start_on_new_page = false;
                $opening->start_on_new_page = true;
            }

            $previous = $entry;
            $changed[] = $entry;
        }

        $changed = array_filter($changed, fn (BookletScore $entry): bool => $entry->isDirty());

        foreach ($changed as $entry) {
            $entry->save();
        }

        return array_values(array_map(fn (BookletScore $entry): int => $entry->id, $changed));
    }
}
