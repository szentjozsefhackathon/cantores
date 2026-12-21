<?php

namespace Database\Factories;

use App\Enums\ScoreFormat;
use App\Models\Booklet;
use App\Models\BookletScore;
use App\Models\Score;
use App\Support\QuoteFields;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookletScore>
 */
class BookletScoreFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booklet_id' => Booklet::factory(),
            'score_id' => Score::factory(),
            'sequence' => 0,
            'settings_override' => null,
            'sections' => null,
            'start_on_new_page' => false,
            'joins_previous' => false,
            'show_slot' => true,
            'show_variation' => false,
            'show_music_title' => true,
            'show_collections' => false,
        ];
    }

    /**
     * A paragraph of instructions rather than a score.
     */
    public function text(string $markdown = 'Álljunk fel.'): static
    {
        return $this->state(fn (): array => [
            'score_id' => null,
            'text' => $markdown,
        ]);
    }

    /**
     * A few bars written straight into the booklet rather than chosen from a
     * score.
     */
    public function notation(ScoreFormat $format, string $source): static
    {
        return $this->state(fn (): array => [
            'score_id' => null,
            'text' => $source,
            'text_format' => $format,
        ]);
    }

    /**
     * This row prints only the given `%section` references, in order.
     *
     * @param  list<int>  $references
     */
    public function withSections(array $references): static
    {
        return $this->state(fn (): array => [
            'sections' => $references,
        ]);
    }

    /** Words set as a picture. */
    public function quote(string $words = 'Én vagyok a világ világossága.', ?string $image = null): static
    {
        return $this->state(fn (): array => [
            'score_id' => null,
            'text' => $words,
            'quote' => QuoteFields::DEFAULTS,
            'quote_image' => $image,
        ]);
    }
}
