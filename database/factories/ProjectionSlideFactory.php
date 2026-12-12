<?php

namespace Database\Factories;

use App\Enums\ScoreFormat;
use App\Models\Projection;
use App\Models\ProjectionSlide;
use App\Models\Score;
use App\Support\QuoteFields;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectionSlide>
 */
class ProjectionSlideFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'projection_id' => Projection::factory(),
            'score_id' => Score::factory(),
            'sequence' => 0,
            'settings_override' => null,
            'excluded_slides' => null,
            'sections' => null,
            'show_slot' => false,
            'show_music_title' => false,
            'show_variation' => false,
            'show_collections' => false,
        ];
    }

    /** A screen of words rather than a score. */
    public function text(string $markdown = 'Álljunk fel.'): static
    {
        return $this->state(fn (): array => [
            'score_id' => null,
            'text' => $markdown,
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

    /** A few bars written straight into the deck rather than chosen from a score. */
    public function notation(ScoreFormat $format, string $source): static
    {
        return $this->state(fn (): array => [
            'score_id' => null,
            'text' => $source,
            'text_format' => $format,
        ]);
    }

    /**
     * This row shows only the given `%section` references, in order.
     *
     * @param  list<int>  $references
     */
    public function withSections(array $references): static
    {
        return $this->state(fn (): array => [
            'sections' => $references,
        ]);
    }
}
