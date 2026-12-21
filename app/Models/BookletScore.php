<?php

namespace App\Models;

use App\Contracts\PlanEntry;
use App\Enums\ScoreFormat;
use Carbon\CarbonImmutable;
use Database\Factories\BookletScoreFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One score's place in one booklet.
 *
 * A pivot with opinions: it carries the order, whether the score insists on
 * starting a fresh page, and the settings someone changed by hand to stop a bad
 * line or page break. Those overrides belong to this row and nowhere else — not
 * to the score, which may not even be the booklet owner's, and not to any other
 * booklet the same score appears in.
 *
 * A row may also carry no score at all: a paragraph of instructions, written in
 * Markdown, that is set between the music — or a few bars written straight into
 * the booklet in one of the score formats, named by `text_format`, and engraved
 * as a score in that format would be.
 *
 * Every row also names the slot it stands in, whether or not it was chosen from
 * a music: that is what lets the editor show the booklet as the plan itself.
 *
 * @property int $id
 * @property int $booklet_id
 * @property int|null $score_id
 * @property int|null $score_file_id
 * @property int|null $music_plan_slot_assignment_id
 * @property int|null $music_plan_slot_plan_id
 * @property int|null $added_music_id
 * @property string|null $text
 * @property ScoreFormat|null $text_format
 * @property array<string, mixed>|null $quote
 * @property string|null $quote_image
 * @property int $sequence
 * @property array<string, mixed>|null $settings_override
 * @property list<int>|null $sections
 * @property bool $start_on_new_page
 * @property bool $joins_previous
 * @property bool $show_slot
 * @property bool $show_variation
 * @property bool $show_music_title
 * @property bool $show_collections
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Booklet $booklet
 * @property-read Score|null $score
 * @property-read ScoreFile|null $scoreFile
 * @property-read MusicPlanSlotAssignment|null $assignment
 * @property-read MusicPlanSlotPlan|null $slotPlan
 * @property-read BookletMusic|null $addedMusic
 *
 * @method static \Database\Factories\BookletScoreFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookletScore newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookletScore newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BookletScore query()
 *
 * @mixin \Eloquent
 */
class BookletScore extends Model implements PlanEntry
{
    /** @use HasFactory<BookletScoreFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'booklet_id',
        'score_id',
        'score_file_id',
        'music_plan_slot_assignment_id',
        'music_plan_slot_plan_id',
        'added_music_id',
        'text',
        'text_format',
        'quote',
        'quote_image',
        'sequence',
        'settings_override',
        'sections',
        'start_on_new_page',
        'joins_previous',
        'show_slot',
        'show_variation',
        'show_music_title',
        'show_collections',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'text_format' => ScoreFormat::class,
            'quote' => 'array',
            'settings_override' => 'array',
            'sections' => 'array',
            'start_on_new_page' => 'boolean',
            'joins_previous' => 'boolean',
            'show_slot' => 'boolean',
            'show_variation' => 'boolean',
            'show_music_title' => 'boolean',
            'show_collections' => 'boolean',
        ];
    }

    /**
     * A row that holds words rather than music.
     */
    public function isText(): bool
    {
        return $this->score_id === null;
    }

    /**
     * Words set as a picture — over or beside a photograph, or on their own.
     */
    public function isQuote(): bool
    {
        return $this->isText() && $this->quote !== null;
    }

    public function booklet(): BelongsTo
    {
        return $this->belongsTo(Booklet::class);
    }

    public function score(): BelongsTo
    {
        return $this->belongsTo(Score::class);
    }

    /**
     * Which of the score's uploaded files is printed here, when the row names
     * one. Null means the score's own default — the oldest file it holds.
     */
    public function scoreFile(): BelongsTo
    {
        return $this->belongsTo(ScoreFile::class);
    }

    /**
     * Where in the plan this score was chosen from — the slot and music that
     * name it on the page.
     */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(MusicPlanSlotAssignment::class, 'music_plan_slot_assignment_id');
    }

    /**
     * The slot occurrence this row stands in — the same one the assignment names,
     * where there is an assignment, and the only answer there is where there is
     * not.
     */
    public function slotPlan(): BelongsTo
    {
        return $this->belongsTo(MusicPlanSlotPlan::class, 'music_plan_slot_plan_id');
    }

    /**
     * The music this row was chosen from when it is one only this document
     * holds — the plan has no assignment to name it by.
     */
    public function addedMusic(): BelongsTo
    {
        return $this->belongsTo(BookletMusic::class, 'added_music_id');
    }
}
