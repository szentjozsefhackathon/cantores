<?php

namespace App\Console\Commands;

use App\Enums\ScoreFormat;
use App\Models\Music;
use App\Models\MusicUrl;
use App\Models\Score;
use App\Models\ScoreUrl;
use App\Models\User;
use App\MusicUrlLabel;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Loads scores that were already transcribed from nepenektar.hu and checked (import/nepenektar-scores/scores.json).
 *
 * Every entry finds its song through the nepenektar.hu link stored on the song. Scores the user
 * already has are never touched: an entry whose tune is already there is skipped. With --complete
 * a score that holds only a part of the tune, usually its first line, gets the whole of it; what it
 * held before is saved under completed-scores/ on the default disk.
 */
class ImportNepenektarScoresCommand extends Command
{
    private const BASE_URL = 'https://nepenektar.hu/idoszak/';

    /** The same page outside the seasons, followed by its id and the last part of the seasonal link. */
    private const SONG_URL = 'https://nepenektar.hu/enek/';

    /** How many letters of the sung text have to agree for two scores to count as the same tune. */
    private const SAME_TEXT_LETTERS = 14;

    /** Fewer notes than this say too little about which tune they belong to. */
    private const FEWEST_NOTES = 8;

    /** @var list<array{id: int, format: string, content: string}> */
    private array $replaced = [];

    private string $backup = '';

    protected $signature = 'cantores:import-nepenektar-scores
                            {file : Path to the prepared JSON file; incipit images are read from the incipits folder beside it}
                            {--user= : User ID or email to own the scores (required)}
                            {--complete : Write the whole tune into scores the user has only a part of}
                            {--dry-run : Report what would happen without saving}';

    protected $description = 'Import prepared nepenektar.hu scores as private scores with a public incipit.';

    public function handle(): int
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

        $this->backup = 'completed-scores/'.now()->format('Y-m-d_His').'.json';
        $created = $skipped = $missing = $completedTotal = 0;

        foreach ($entries as $entry) {
            $label = "{$entry['id']} {$entry['title']}";
            $music = $this->resolveMusic($entry);

            if ($music === null) {
                $this->warn("{$label}: no song has this link, skipped");
                $missing++;

                continue;
            }

            $existing = Score::query()->with('urls')->whereBelongsTo($user)->whereBelongsTo($music)->get();

            $completed = $this->option('complete') ? $this->completeScores($existing, $entry, dirname($path)) : 0;
            $completedTotal += $completed;

            if ($completed > 0) {
                $this->line("{$label}: completed");
            }

            $missingScores = array_values(array_filter(
                $entry['scores'],
                fn (array $item): bool => ! $this->alreadyThere($existing, $entry, $item),
            ));

            if ($missingScores === []) {
                if ($completed === 0) {
                    $this->line("{$label}: already there, skipped");
                    $skipped++;
                }

                continue;
            }

            if (! $this->option('dry-run')) {
                DB::transaction(fn () => $this->createScores($user, $music, $entry, $missingScores, $existing->isNotEmpty(), dirname($path)));
            }

            $this->line("{$label}: ".implode(', ', array_column($missingScores, 'format')));
            $created += count($missingScores);
        }

        if ($this->replaced !== []) {
            $this->info("The former content of the completed scores is in {$this->backup}.");
        }

        if ($this->option('complete')) {
            $this->info(($this->option('dry-run') ? 'Would complete' : 'Completed').": {$completedTotal} scores.");
        }

        $verb = $this->option('dry-run') ? 'Would import' : 'Imported';
        $this->info("{$verb}: {$created} scores. Songs already complete: {$skipped}, song not found: {$missing}.");

        return self::SUCCESS;
    }

    private function resolveUser(): ?User
    {
        $user = (string) $this->option('user');

        return is_numeric($user) ? User::find((int) $user) : User::where('email', $user)->first();
    }

    /**
     * One page can be linked from several songs; the one titled like the page is meant.
     *
     * @param  array{id: int, title: string, links: list<string>}  $entry
     */
    private function resolveMusic(array $entry): ?Music
    {
        return $this->musicLinkedTo(array_map(fn (string $link): string => self::BASE_URL.$link, $entry['links']), $entry['title'])
            ?? $this->musicLinkedTo(array_map(fn (string $link): string => self::SONG_URL.$entry['id'].'/'.basename($link), $entry['links']), $entry['title']);
    }

    /**
     * @param  list<string>  $urls
     */
    private function musicLinkedTo(array $urls, string $title): ?Music
    {
        return Music::query()
            ->whereIn('id', MusicUrl::query()->whereIn('url', $urls)->select('music_id'))
            ->orderBy('id')
            ->get()
            ->sortByDesc(fn (Music $music): int => similar_text($this->letters($music->title), $this->letters($title)))
            ->first();
    }

    /**
     * Whether this score was imported before, or the user has the same tune or the same words from elsewhere.
     *
     * @param  Collection<int, Score>  $existing
     * @param  array{links: list<string>}  $entry
     * @param  array{format: string, content: string}  $item
     */
    private function alreadyThere(Collection $existing, array $entry, array $item): bool
    {
        $isText = $item['format'] === ScoreFormat::ChordPro->value;
        $sourceUrl = self::BASE_URL.$entry['links'][0];
        $text = substr($this->words($item['format'], $item['content']), 0, self::SAME_TEXT_LETTERS);

        return $existing
            ->filter(fn (Score $score): bool => $score->content !== null && ($score->format === ScoreFormat::ChordPro) === $isText)
            ->contains(function (Score $score) use ($sourceUrl, $isText, $text): bool {
                if ($score->urls->contains('url', $sourceUrl)) {
                    return true;
                }

                // Another page of the site with the same words is there for its other tune.
                if (! $isText && $score->urls->contains(fn (ScoreUrl $link): bool => str_starts_with($link->url, self::BASE_URL))) {
                    return false;
                }

                $other = substr($this->words($score->format->value, $score->content), 0, 3 * self::SAME_TEXT_LETTERS);

                // Without words on either side there is nothing to tell two tunes apart by.
                return $text === '' || $other === '' || str_contains($other, $text);
            });
    }

    /**
     * Writes each tune of the entry into the first score that holds only a part of it.
     *
     * @param  Collection<int, Score>  $existing
     * @param  array{scores: list<array{format: string, content: string, incipit: string|null}>}  $entry
     */
    private function completeScores(Collection $existing, array $entry, string $directory): int
    {
        $completed = 0;

        foreach ($entry['scores'] as $item) {
            $score = $item['format'] === ScoreFormat::ChordPro->value
                ? null
                : $existing->first(fn (Score $score): bool => $this->isPartOf($score, $item));

            if ($score === null) {
                continue;
            }

            $former = ['id' => $score->id, 'format' => $score->format->value, 'content' => $score->content];
            preg_match_all('/^%option.*$/m', $score->content, $options);

            // Filled on a dry run too, so that the checks after this one see the whole tune.
            $score->fill([
                'format' => ScoreFormat::from($item['format']),
                'content' => implode("\n", [...($former['format'] === $item['format'] ? $options[0] : []), $item['content']]),
            ]);

            if (! $this->option('dry-run')) {
                $this->replaced[] = $former;
                Storage::put($this->backup, (string) json_encode($this->replaced, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                $score->save();
                $this->storeIncipit($score, $item, $directory);
            }

            $completed++;
        }

        return $completed;
    }

    /**
     * Whether the score holds a stretch of this tune and clearly not all of it.
     *
     * @param  array{format: string, content: string}  $item
     */
    private function isPartOf(Score $score, array $item): bool
    {
        if ($score->content === null || ! in_array($score->format, [ScoreFormat::Abc, ScoreFormat::Aretino], true)) {
            return false;
        }

        // With all the words there, only something wordless could be added, such as an alleluia's empty psalm tone.
        $words = strlen($this->words($score->format->value, $score->content));

        if ($words > 0 && $words >= strlen($this->words($item['format'], $item['content']))) {
            return false;
        }

        $part = $this->melody($score->content);
        $whole = $this->melody($item['content']);
        $length = strlen($part);

        if ($length < self::FEWEST_NOTES || $length > 0.85 * strlen($whole)) {
            return false;
        }

        // The part may have a repeat written out that the whole tune has as a sign.
        foreach ([$whole, $this->melody($item['content'], unfoldRepeats: true)] as $melody) {
            if (str_contains($melody, $part) || levenshtein(substr($melody, 0, $length), $part) <= ceil($length / 8)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The note names of an ABC or Aretino source one after the other, without octave and rhythm.
     */
    private function melody(string $content, bool $unfoldRepeats = false): string
    {
        $music = (string) preg_replace(['/^\s*n:/m', '/^\s*(?:[A-Za-z+]:|%).*$/m', '/"[^"]*"|![^!]*!|\{[^}]*\}|\((?:[gcf]\d|K[^)]*|[a-gA-G][#bnx]+)\)/'], '', $content);

        if ($unfoldRepeats) {
            $music = str_replace(['::', '|:', ':|'], ['><', '<', '>'], $music);
            $music = (string) preg_replace_callback('/([^<>]*)>/', fn (array $repeat): string => $repeat[1].$repeat[1], $music);
        }

        return (string) preg_replace('/[^a-g]/', '', strtolower($music));
    }

    /**
     * The bare letters of what is sung, whichever way the source writes it.
     */
    private function words(string $format, string $content): string
    {
        return $this->letters((string) match (ScoreFormat::from($format)) {
            ScoreFormat::ChordPro => preg_replace('/^\s*%.*$|\{[^}]*\}|\[[^\]]*\]/m', '', $content),
            ScoreFormat::Gabc => preg_replace('/^.*%%|\([^)]*\)/s', '', $content),
            default => $this->sungText($content),
        });
    }

    /**
     * The letters sung under the notes of an ABC or Aretino source.
     */
    private function sungText(string $content): string
    {
        preg_match_all('/^(?:w|\+):(.*)$/m', $content, $lines);

        return (string) preg_replace('/<[^>]*>|\d+\w?\./', '', implode(' ', $lines[1]));
    }

    private function letters(string $text): string
    {
        return (string) preg_replace('/[^a-z]/', '', Str::lower(Str::ascii($text)));
    }

    /**
     * @param  array{id: int, title: string, links: list<string>}  $entry
     * @param  list<array{format: string, content: string, variation: string|null, public_preview: bool, incipit: string|null}>  $items
     */
    private function createScores(User $user, Music $music, array $entry, array $items, bool $hasOthers, string $directory): void
    {
        foreach ($items as $item) {
            $score = Score::create([
                'user_id' => $user->id,
                'music_id' => $music->id,
                'title' => $entry['title'],
                // Beside other versions of the song a nameless one could not be told apart.
                'variation_name' => $item['variation'] ?? ($hasOthers ? Str::limit($entry['title'], 100).' (Népénektár)' : null),
                'format' => ScoreFormat::from($item['format']),
                'content' => $item['content'],
                'public_preview' => $item['public_preview'],
            ]);

            $score->urls()->create([
                'url' => self::BASE_URL.$entry['links'][0],
                'label' => MusicUrlLabel::SheetMusic,
            ]);

            $this->storeIncipit($score, $item, $directory);
        }
    }

    /**
     * @param  array{incipit: string|null}  $item
     */
    private function storeIncipit(Score $score, array $item, string $directory): void
    {
        $incipit = $item['incipit'] === null ? null : $directory.'/incipits/'.basename($item['incipit']);

        if ($incipit !== null && is_file($incipit)) {
            Storage::put($score->incipit_path, (string) file_get_contents($incipit));
        }
    }
}
