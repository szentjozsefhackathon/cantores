<?php

namespace App\Console\Commands;

use App\Enums\MusicScopeType;
use App\Models\Celebration;
use App\Models\Music;
use App\Models\MusicAssignmentFlag;
use App\Models\MusicPlan;
use App\Models\MusicPlanSlot;
use App\Models\MusicPlanSlotAssignment;
use App\Models\MusicPlanSlotPlan;
use App\Models\User;
use App\Services\LiturgicalInfoService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Loads énekrendek that were already read and checked by hand (import/enekrend/<year>.json).
 *
 * The file names every song by songbook number and title, so nothing is interpreted here:
 * a song that does not match on both is reported and left out, never guessed.
 */
class ImportEnekrendCommand extends Command
{
    private const SOURCE_MARKER = 'liturgia.hu énekrend';

    protected $signature = 'cantores:import-enekrend
                            {file : Path to the prepared JSON file, e.g. import/enekrend/2027.json}
                            {--user= : User ID or email to own the plans (required)}
                            {--from= : First day to import (Y-m-d)}
                            {--to= : Last day to import (Y-m-d)}
                            {--dry-run : Report what would happen without saving}';

    protected $description = 'Import prepared liturgia.hu énekrendek as private music plans.';

    /** @var Collection<string, MusicPlanSlot> */
    private Collection $slots;

    /** @var Collection<string, int> */
    private Collection $flags;

    public function handle(LiturgicalInfoService $calendar): int
    {
        $user = $this->resolveUser();
        if (! $user) {
            $this->error('User not found. Pass an ID or email with --user.');

            return self::FAILURE;
        }

        $path = $this->argument('file');
        $entries = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($entries)) {
            $this->error("Not a readable JSON file: {$path}");

            return self::FAILURE;
        }

        $this->slots = MusicPlanSlot::query()->where('is_custom', false)->get()
            ->keyBy(fn (MusicPlanSlot $slot): string => trim($slot->name));
        $this->flags = MusicAssignmentFlag::query()->pluck('id', 'name');

        $entries = collect($entries)
            ->when($this->option('from'), fn (Collection $all, string $from) => $all->where('date', '>=', $from))
            ->when($this->option('to'), fn (Collection $all, string $to) => $all->where('date', '<=', $to));

        $created = $skipped = $failed = 0;

        foreach ($entries as $entry) {
            $label = $entry['date'].' '.($entry['celebration'] ?? $entry['custom_celebration']);

            $payload = $entry['celebration'] === null
                ? null
                : collect($calendar->getCelebrations($entry['date']))
                    ->first(fn (array $item): bool => ($item['name'] ?? $item['title'] ?? null) === $entry['celebration']);

            if ($entry['celebration'] !== null && $payload === null) {
                $this->warn("{$label}: not in the liturgical calendar, skipped");
                $failed++;

                continue;
            }

            if ($this->alreadyPlanned($user, $entry, $payload)) {
                $this->line("{$label}: already has a plan, skipped");
                $skipped++;

                continue;
            }

            [$songs, $problems] = $this->resolveSongs($entry);
            foreach ($problems as $problem) {
                $this->warn("{$label}: {$problem}");
            }

            if (! $this->option('dry-run')) {
                DB::transaction(fn () => $this->createPlan($user, $entry, $payload, $songs, $problems));
            }

            $created++;
        }

        $verb = $this->option('dry-run') ? 'Would create' : 'Created';
        $this->info("{$verb}: {$created}, already planned: {$skipped}, not in calendar: {$failed}.");

        return self::SUCCESS;
    }

    private function resolveUser(): ?User
    {
        $user = (string) $this->option('user');

        return is_numeric($user) ? User::find((int) $user) : User::where('email', $user)->first();
    }

    private function sourceNote(array $entry): string
    {
        return self::SOURCE_MARKER.' '.$entry['id'];
    }

    /**
     * Whether this entry was imported before, or the user made their own plan for the celebration.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>|null  $payload
     */
    private function alreadyPlanned(User $user, array $entry, ?array $payload): bool
    {
        $plans = MusicPlan::query()->where('user_id', $user->id);

        if ((clone $plans)->where('private_notes', 'like', $this->sourceNote($entry).'%')->exists()) {
            return true;
        }

        return $payload !== null && $plans
            ->where(fn ($query) => $query->whereNull('private_notes')
                ->orWhere('private_notes', 'not like', self::SOURCE_MARKER.'%'))
            ->whereHas('celebration', fn ($query) => $query
                ->where('is_custom', false)
                ->whereDate('actual_date', $entry['date'])
                ->where('name', $entry['celebration']))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: array<string, list<array{music_id: int, flag: string|null, verses: list<int>}>>, 1: list<string>}
     */
    private function resolveSongs(array $entry): array
    {
        $songs = [];
        $problems = array_map(fn (string $missing): string => "no such song: {$missing}", $entry['unresolved']);

        foreach ($entry['slots'] as $slotName => $items) {
            $songs[$slotName] = [];

            foreach ($items as $item) {
                [$book, $number] = explode(' ', $item['ref'], 2);

                $matches = Music::query()
                    ->where('title', $item['title'])
                    ->where('is_private', false)
                    ->whereHas('collections', fn ($query) => $query
                        ->where('abbreviation', $book)
                        ->where('music_collection.order_number', $number))
                    ->pluck('id');

                if ($matches->count() !== 1) {
                    $problems[] = "{$slotName}: {$item['ref']} \"{$item['title']}\" matches {$matches->count()} songs";

                    continue;
                }

                $songs[$slotName][] = [
                    'music_id' => $matches->first(),
                    'flag' => $item['flag'],
                    'verses' => $item['verses'],
                ];
            }
        }

        return [$songs, $problems];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>|null  $payload
     * @param  array<string, list<array{music_id: int, flag: string|null, verses: list<int>}>>  $songs
     * @param  list<string>  $problems
     */
    private function createPlan(User $user, array $entry, ?array $payload, array $songs, array $problems): void
    {
        $notes = array_filter([$this->sourceNote($entry), $entry['source'], $entry['variant'], ...$problems]);

        $plan = MusicPlan::create([
            'user_id' => $user->id,
            'genre_id' => $user->current_genre_id,
            'is_private' => true,
            'private_notes' => implode("\n", $notes),
        ]);

        if ($payload === null) {
            $plan->createCustomCelebration($entry['custom_celebration'], CarbonImmutable::parse($entry['date']));
        } else {
            $plan->celebration()->associate(Celebration::fromLiturgicalPayload($payload, $entry['date']));
            $plan->save();
        }

        foreach ($this->inServiceOrder(array_keys($songs)) as $index => $slotName) {
            $slot = $this->slots->get($slotName) ?? $plan->createCustomSlot(['name' => $slotName]);

            $slotPlan = MusicPlanSlotPlan::create([
                'music_plan_id' => $plan->id,
                'music_plan_slot_id' => $slot->id,
                'sequence' => $index + 1,
            ]);

            foreach ($songs[$slotName] as $position => $song) {
                $assignment = MusicPlanSlotAssignment::create([
                    'music_plan_slot_plan_id' => $slotPlan->id,
                    'music_id' => $song['music_id'],
                    'music_sequence' => $position + 1,
                    'music_assignment_flag_id' => $song['flag'] === null ? null : $this->flags->get($song['flag']),
                ]);

                foreach ($song['verses'] as $verse) {
                    $assignment->scopes()->create([
                        'scope_type' => MusicScopeType::STANZA,
                        'scope_number' => $verse,
                    ]);
                }
            }
        }
    }

    /**
     * Shared slots by their priority; a slot only this plan has stays behind the one it was listed after.
     *
     * @param  list<string>  $slotNames
     * @return list<string>
     */
    private function inServiceOrder(array $slotNames): array
    {
        $previous = 0;
        $order = [];

        foreach ($slotNames as $slotName) {
            $previous = $this->slots->get($slotName)?->priority ?? $previous;
            $order[$slotName] = $previous;
        }

        asort($order);

        return array_keys($order);
    }
}
