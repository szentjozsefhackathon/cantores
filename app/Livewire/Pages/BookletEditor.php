<?php

namespace App\Livewire\Pages;

use App\Enums\BookletOrientation;
use App\Enums\BookletPageSize;
use App\Facades\GenreContext;
use App\Models\Booklet;
use App\Models\BookletMusic;
use App\Models\BookletScore;
use App\Models\Music;
use App\Models\MusicPlan;
use App\Models\MusicPlanSlotAssignment;
use App\Models\MusicPlanSlotPlan;
use App\Models\Score;
use App\Models\ScoreFile;
use App\Services\BookletJoins;
use App\Services\BookletRenderPayload;
use App\Services\PlanOrder;
use App\Services\PlanOutline;
use App\Services\PlanScoreRepeat;
use App\Services\PlanScoreToggle;
use App\Support\BookletSettingFields;
use App\Support\BookletStyles;
use App\Support\ImpositionLayout;
use App\Support\QuoteFields;
use App\Support\ScoreSections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View as IlluminateView;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * The plan on the left, the pages on the right.
 *
 * The component owns the choosing: which scores are in, in what order, what is
 * said above each of them, and what had to be nudged to make each one sit well.
 * It owns none of the drawing — every page is engraved in the browser from the
 * scores themselves, because that is where the four renderers live and because
 * nothing about a booklet is worth storing as a picture.
 *
 * The choosing is done on the plan itself rather than beside it: PlanOutline
 * puts the two together, and the order it reads out of the plan is the order the
 * pages are printed in. So a booklet's shape is the service's shape — a slot may
 * be moved against the plan, a music only inside its slot, a score only inside
 * its music — and the one flat list of sequences is written from the tree rather
 * than kept in step with it by hand.
 */
class BookletEditor extends Component
{
    use AuthorizesRequests;

    public Booklet $booklet;

    #[Validate('required|string|max:255')]
    public string $title = '';

    #[Validate('required|string')]
    public string $pageSize = 'a5';

    #[Validate('required|string')]
    public string $orientation = 'portrait';

    #[Validate('required|numeric|min:0|max:60')]
    public float $marginMm = 12;

    #[Validate('required|numeric|min:5|max:24')]
    public float $lyricSizePt = 10.5;

    #[Validate('required|numeric|min:2|max:20')]
    public float $staffHeightMm = 6;

    /**
     * The typography the whole booklet is set in.
     *
     * One press rather than a face and the numbers that have to agree with it:
     * choosing a style writes the face, the sizes and both lyric gaps at once,
     * and touches neither the paper nor one per-score override. See
     * BookletStyles — and note that it is read back off the face rather than
     * stored, so the two can never disagree.
     */
    public string $style = BookletStyles::DEFAULT;

    /**
     * How big a heading is beside the lyrics it stands over.
     */
    #[Validate('required|numeric|min:0.5|max:2')]
    public float $headingScale = 0.9;

    /**
     * How large the words the booklet says rather than sings are set, and how
     * far apart their lines stand.
     *
     * A factor of the lyric size rather than a size of its own, so a rubric
     * keeps its relation to the music when the booklet is resized — the same
     * bargain the heading scale makes. A row may still say otherwise for itself.
     */
    #[Validate('required|numeric|min:0.3|max:4')]
    public float $textSizeScale = 1.0;

    #[Validate('required|numeric|min:0.8|max:3')]
    public float $textLineHeight = 1.45;

    /**
     * How far apart ABC staves stand throughout the booklet.
     *
     * The one format-specific knob on an otherwise format-blind toolbar, and it
     * earns its place: abc2svg reserves this space above the first staff as well
     * as between two of them, so on a booklet page it is both how tightly the
     * music stacks and how close a heading sits to it. A score that needs
     * different can still say so on its own row.
     */
    #[Validate('required|numeric|min:0|max:120')]
    public float $abcStaffSep = 25;

    /**
     * How far the first line of lyrics stands below the staff, as a factor of
     * the face's own ascent, and how far two lyric lines stand apart.
     *
     * The style is meant to have got both of these right, so they sit here as
     * the way out of a style rather than as the way into one: a booklet whose
     * chant needs its stanzas a hair tighter than the Graduále draws them says
     * so without leaving the style.
     */
    #[Validate('required|numeric|min:0.5|max:3')]
    public float $abcLyricFirstSkip = 1.4;

    #[Validate('required|numeric|min:0.5|max:3')]
    public float $abcLyricSkip = 0.9;

    /**
     * The paragraph just added, so that it opens ready to be written in.
     *
     * Which panels a row has open is the row's own business, and a row is only
     * told anything when it is first drawn — so this is how a brand new one is
     * handed the news that it is new.
     */
    public ?int $openedTextId = null;

    /**
     * The celebration being looked for in the plan picker.
     *
     * Only ever shown to a booklet started without a plan: one that has a
     * service behind it is choosing from that service, not from a list of
     * them.
     */
    public string $planSearch = '';

    /**
     * Where a music picked in the search will be added: a slot's id, or null for
     * between slots. Only read while the search is open.
     */
    public ?int $addingMusicToSlot = null;

    /**
     * The music just added, so that it opens with its scores on offer.
     */
    public ?int $openedAddedMusicId = null;

    public function mount(Booklet $booklet): void
    {
        $this->authorize('update', $booklet);

        $this->booklet = $booklet;
        $this->title = $booklet->title;
        $this->pageSize = $booklet->page_size->value;
        $this->orientation = $booklet->orientation->value;
        $this->marginMm = $booklet->margin_mm;
        $this->lyricSizePt = $booklet->lyric_size_pt;
        $this->staffHeightMm = $booklet->staff_height_mm;
        $this->headingScale = $booklet->heading_scale;
        $this->textSizeScale = $booklet->text_size_scale;
        $this->textLineHeight = $booklet->text_line_height;
        $this->abcStaffSep = $booklet->abc_staff_sep;
        $this->abcLyricFirstSkip = $booklet->abc_lyric_first_skip;
        $this->abcLyricSkip = $booklet->abc_lyric_skip;
        $this->style = $booklet->style();

        $this->normalizeOrder();
    }

    /**
     * Copy this booklet, then go straight to the copy — the fast way to a 4:3
     * variation or an A4 sibling with a few extra scores, without leaving the
     * editor to find it in the list.
     */
    public function duplicate(): void
    {
        $this->authorize('update', $this->booklet);
        $this->authorize('create', Booklet::class);

        $copy = $this->booklet->duplicate();

        $this->redirectRoute('booklets.edit', ['booklet' => $copy->id], navigate: true);
    }

    public function delete(): void
    {
        $this->authorize('delete', $this->booklet);

        $this->booklet->delete();

        $this->redirectRoute('plan-documents', navigate: true);
    }

    /**
     * The one rule that cannot be stated as an attribute: a booklet is set in
     * one of the three named styles, and that list lives in BookletStyles.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'style' => ['required', 'string', Rule::in(BookletStyles::keys())],
        ];
    }

    /**
     * Put the whole booklet into one style.
     *
     * Everything typographic is written at once and saved once, so one press is
     * one render. Nothing physical moves — a cantor picks A5 because that is the
     * paper in the printer, and then tries all three styles on it — and no
     * per-score override is touched, which is what makes it safe to try them on
     * a service already fitted onto four sides.
     */
    public function updatedStyle(): void
    {
        $this->authorize('update', $this->booklet);
        $this->validateOnly('style');

        $columns = BookletStyles::defaults($this->style);

        // The face goes in with them, in the same one write — which is what
        // makes one press one render, and what keeps the face and the spacing
        // that face needs from ever coming apart.
        $this->lyricSizePt = $columns['lyric_size_pt'];
        $this->staffHeightMm = $columns['staff_height_mm'];
        $this->headingScale = $columns['heading_scale'];
        $this->abcStaffSep = $columns['abc_staff_sep'];
        $this->abcLyricFirstSkip = $columns['abc_lyric_first_skip'];
        $this->abcLyricSkip = $columns['abc_lyric_skip'];

        $this->writeGeometry($columns['text_font']);
    }

    public function rendering(IlluminateView $view): void
    {
        $view->layout('layouts::app', ['title' => $this->booklet->title]);
    }

    /**
     * The booklet as the plan it was made from: slots, their music, and what of
     * it was taken.
     *
     * This is the whole left-hand pane, and it is also the order the booklet is
     * printed in — walking it is what the sequences are written from, so the pane
     * and the pages can never say different things.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function outline(): array
    {
        return app(PlanOutline::class)->for(
            $this->booklet,
            $this->entries,
            $this->chosenFiles,
        );
    }

    /**
     * The chosen entries, in order.
     *
     * @return Collection<int, BookletScore>
     */
    #[Computed]
    public function entries(): Collection
    {
        return app(BookletRenderPayload::class)->entriesOf($this->booklet);
    }

    /**
     * What the browser needs to draw the booklet.
     *
     * Built by BookletRenderPayload rather than here, because the musicians
     * reading the shared link draw the same pages from the same payload and the
     * two must not be able to disagree.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function renderPayload(): array
    {
        return app(BookletRenderPayload::class)->entries(
            $this->booklet,
            $this->entries,
            $this->entrySources,
            $this->headings,
        );
    }

    /**
     * What is printed above each entry, resolved from the plan rather than
     * stored. BookletRenderPayload owns the rules; the pane and the pages both
     * read them from there.
     *
     * @return array<int, array{slot: ?string, music: ?string, reference: ?string, variation: ?string}>
     */
    #[Computed]
    public function headings(): array
    {
        return app(BookletRenderPayload::class)->headingsFor($this->entries, Auth::user());
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function geometry(): array
    {
        return $this->booklet->geometry();
    }

    /**
     * The ways this booklet's pages can be arranged on the paper.
     *
     * Decided here rather than in the browser so that the paper sizes are known
     * in one place, and pushed to the browser on every change: choosing A4 greys
     * the imposed exports out, and choosing A5 again brings them back, without
     * the export button hearing it from anywhere else.
     *
     * @return list<string>
     */
    #[Computed]
    public function impositions(): array
    {
        return ImpositionLayout::offeredFor($this->booklet);
    }

    /**
     * The typed source of each score in the booklet, resolved once per render:
     * both the pages and the ticks in the list are drawn from it.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function entrySources(): Collection
    {
        return app(BookletRenderPayload::class)->sourcesFor($this->entries, Auth::user());
    }

    /**
     * Which uploaded file each row of the booklet actually draws, keyed by row.
     *
     * Resolved rather than read off the rows: a row that names no file is the
     * score's default file, and it ticks that file's line.
     *
     * Keyed rather than listed, because the question the plan pane asks is what
     * *this music* has already taken — see PlanOutline::taken(). A music sung
     * twice in one service has two places in the pane, and each of them must be
     * able to take the same score.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function chosenFiles(): array
    {
        $sources = $this->entrySources;

        return $this->entries
            ->whereNotNull('score_id')
            ->mapWithKeys(function (BookletScore $entry) use ($sources): array {
                $source = $sources->get($entry->score_id);
                $fileId = $source === null ? null : app(BookletRenderPayload::class)->fileOf($entry, $source)['file_id'];

                return $fileId === null ? [] : [$entry->id => $fileId];
            })
            ->all();
    }

    /**
     * The offered score being looked at, and which of its files.
     *
     * Null when nothing is open. A row of the booklet carries its own preview and
     * needs none of this — it is drawn straight out of the payload the browser
     * already holds — but a score the booklet has not taken is nowhere in that
     * payload, so this is the one preview the server has to answer for.
     */
    public ?int $previewScoreId = null;

    public ?int $previewFileId = null;

    /**
     * Whether that preview stands open — the modal's own switch, which it turns
     * off itself when it is dismissed.
     */
    public bool $showingScorePreview = false;

    /**
     * Open the preview on a score the booklet has not taken, or shut it.
     *
     * Pressing the same line again shuts it, which is what the eye beside it
     * reads as. The score is not checked here: nothing is written, and what may
     * be drawn is decided where it is built — see BookletRenderPayload::preview().
     */
    public function previewScore(int $scoreId, ?int $fileId = null): void
    {
        $same = $this->previewScoreId === $scoreId && $this->previewFileId === $fileId;

        $this->previewScoreId = $same ? null : $scoreId;
        $this->previewFileId = $same ? null : $fileId;
        $this->showingScorePreview = ! $same;
    }

    /** Dismissed. What it was looking at goes with it. */
    public function updatedShowingScorePreview(bool $open): void
    {
        if (! $open) {
            $this->previewScoreId = null;
            $this->previewFileId = null;
        }
    }

    /**
     * That score shaped as a row, for the same viewer the preview uses for a row
     * that is already in the booklet.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function scorePreview(): ?array
    {
        if ($this->previewScoreId === null) {
            return null;
        }

        return app(BookletRenderPayload::class)->preview($this->booklet, $this->previewScoreId, $this->previewFileId, Auth::user());
    }

    /**
     * What that preview is called: the file's name where the offered line was a
     * file, and the score's own otherwise — the same words the line itself says.
     */
    #[Computed]
    public function previewTitle(): ?string
    {
        if ($this->previewScoreId === null) {
            return null;
        }

        $score = Score::find($this->previewScoreId);

        if (! $score instanceof Score) {
            return null;
        }

        $file = $this->previewFileId === null ? null : $score->files->firstWhere('id', $this->previewFileId);

        return $file instanceof ScoreFile ? $file->displayName() : $score->variationLabel();
    }

    /**
     * The plans this booklet could be given, when it was started without one —
     * the viewer's own, newest first, because a booklet is nearly always for
     * the service being prepared.
     *
     * @return Collection<int, MusicPlan>
     */
    #[Computed]
    public function selectablePlans(): Collection
    {
        $search = trim($this->planSearch);

        return MusicPlan::query()
            ->where('user_id', Auth::id())
            ->with('celebration')
            ->when($search !== '', fn (Builder $query) => $query->whereHas(
                'celebration',
                fn (Builder $celebration) => $celebration->where('name', 'ilike', "%{$search}%")
            ))
            ->latest('created_at')
            ->limit(25)
            ->get();
    }

    /**
     * Give a booklet that was started from nothing the service it is for.
     *
     * A booklet without a plan can hold words and nothing else, so this is the
     * way out of that: the pane fills with the plan's slots and their music,
     * and everything already written stays where it was written — the
     * paragraphs belong to no slot, and a plan arriving underneath them does
     * not move them.
     */
    public function attachPlan(int $planId): void
    {
        $this->authorize('update', $this->booklet);
        $this->ensureNoPlanYet();

        $plan = MusicPlan::query()->findOrFail($planId);
        abort_unless(Gate::allows('view', $plan), 403);

        $this->writePlan($plan);

        $this->modal('booklet-plan')->close();
    }

    /**
     * Start the service itself from here.
     *
     * Someone who began with the booklet has the words but not yet the plan,
     * and sending them away to make one loses the booklet they are standing in.
     * So the plan is made here and hung on the booklet; what is sung where is
     * still the plan editor's business, one click away in the pane.
     */
    public function createPlan(): void
    {
        $this->authorize('update', $this->booklet);
        $this->authorize('create', MusicPlan::class);
        $this->ensureNoPlanYet();

        $plan = MusicPlan::create([
            'user_id' => Auth::id(),
            'is_private' => true,
            'genre_id' => GenreContext::getId(),
        ]);

        $plan->createCustomCelebration('Egyedi ünnep');

        $this->writePlan($plan);

        $this->modal('booklet-plan')->close();

        $this->dispatch('toast', message: __('Music plan created. Open it to say what is sung where.'), type: 'success');
    }

    /**
     * A booklet is given its plan once and keeps it.
     *
     * The rows already chosen name the slots and the music of the plan they
     * were taken from, so a plan swapped under them would leave the pane
     * describing a service the booklet is not.
     */
    private function ensureNoPlanYet(): void
    {
        abort_unless($this->booklet->music_plan_id === null, 403);
    }

    private function writePlan(MusicPlan $plan): void
    {
        $this->booklet->music_plan_id = $plan->getKey();

        // A booklet started from nothing is called nothing in particular, so it
        // takes the name the plan would have given it had it been started
        // there. One the cantor has already named keeps that name.
        if ($this->title === __('Booklet')) {
            $this->title = Booklet::titleFor($plan);
            $this->booklet->title = $this->title;
        }

        $this->booklet->save();
        $this->booklet->setRelation('musicPlan', $plan);

        $this->planSearch = '';

        $this->forgetEntries();
    }

    /**
     * A knob on the geometry bar was turned.
     *
     * Nothing this component renders depends on the geometry: the pages are
     * drawn in the browser from the payload forgetEntries() dispatches, and the
     * knobs themselves are bound with wire:model. So the view is not rendered
     * again — it is the whole plan pane, a few hundred kilobytes that the
     * browser would otherwise have to morph before it could start on the pages.
     * The title is the exception, since the document switcher prints it. A
     * value that fails validation throws before skipRender() and renders as
     * usual, so its error is still shown.
     */
    public function updated(string $property): void
    {
        if (! in_array($property, ['title', 'pageSize', 'orientation', 'marginMm', 'lyricSizePt', 'staffHeightMm', 'headingScale', 'textSizeScale', 'textLineHeight', 'abcStaffSep', 'abcLyricFirstSkip', 'abcLyricSkip'], true)) {
            return;
        }

        $this->saveGeometry();

        if ($property !== 'title') {
            $this->skipRender();
        }
    }

    public function saveGeometry(): void
    {
        // The face moves only when a style is chosen. A booklet set in a face
        // no style claims — Inter or Barlow Condensed, from before styles
        // existed — keeps it until somebody picks one, rather than losing it to
        // an unrelated nudge of the margin.
        $this->writeGeometry($this->booklet->text_font);
    }

    private function writeGeometry(string $textFont): void
    {
        $this->authorize('update', $this->booklet);
        $this->validate();

        $this->booklet->update([
            'title' => $this->title,
            'page_size' => BookletPageSize::from($this->pageSize),
            'orientation' => BookletOrientation::from($this->orientation),
            'margin_mm' => $this->marginMm,
            'lyric_size_pt' => $this->lyricSizePt,
            'staff_height_mm' => $this->staffHeightMm,
            'text_font' => $textFont,
            'heading_scale' => $this->headingScale,
            'text_size_scale' => $this->textSizeScale,
            'text_line_height' => $this->textLineHeight,
            'abc_staff_sep' => $this->abcStaffSep,
            'abc_lyric_first_skip' => $this->abcLyricFirstSkip,
            'abc_lyric_skip' => $this->abcLyricSkip,
        ]);

        unset($this->geometry, $this->impositions);

        $this->forgetEntries();
    }

    /**
     * Add or remove one score, or one of the files it holds.
     *
     * Adding checks that the viewer may actually read it, so a score id typed
     * into a request cannot pull someone else's work into a booklet, and a file
     * id is honoured only where it is one of that score's own drawable files.
     * The assignment it was chosen from rides along, and the slot with it,
     * because that — not the score — is what names it on the page and what says
     * where it lands: under its own music, in its own slot, rather than at the
     * end. Nothing has to be moved into place afterwards, because the order is
     * read back off the plan.
     *
     * A score holding several files may be in the booklet several times over,
     * once per file, so it is the file that is toggled rather than the score.
     */
    public function toggleScore(int $scoreId, ?int $assignmentId = null, ?int $fileId = null, ?int $addedMusicId = null): void
    {
        $this->authorize('update', $this->booklet);

        $runs = app(BookletJoins::class)->runs($this->booklet);

        app(PlanScoreToggle::class)->toggle($this->booklet, Auth::user(), $scoreId, $assignmentId, $fileId, $addedMusicId);

        $this->settleJoins($runs);

        $this->forgetEntries();
    }

    /**
     * Open the music search for a music this booklet will hold and its plan will
     * not — inside a slot, or between slots when none is given.
     */
    public function startAddingMusic(?int $slotPlanId = null): void
    {
        $this->authorize('update', $this->booklet);

        $this->addingMusicToSlot = $this->slotInPlan($slotPlanId);

        $this->modal('booklet-add-music')->show();
    }

    /**
     * Add the music picked in the search, at the end of where it was asked for.
     *
     * No score of it is taken: which engraving is printed is the choice this
     * editor exists for.
     */
    #[On('music-selected-booklet')]
    public function addMusic(int $musicId): void
    {
        $this->authorize('update', $this->booklet);

        $music = Music::query()->visibleTo(Auth::user())->find($musicId);

        if (! $music instanceof Music) {
            return;
        }

        $slotPlanId = $this->slotInPlan($this->addingMusicToSlot);

        $added = $this->booklet->addedMusics()->create([
            'music_id' => $music->id,
            'music_plan_slot_plan_id' => $slotPlanId,
            'sequence' => app(PlanOutline::class)->appendIndex($this->outline, $slotPlanId, null),
        ]);

        $this->addingMusicToSlot = null;
        $this->openedAddedMusicId = $added->id;

        $this->modal('booklet-add-music')->close();

        $this->forgetEntries();
    }

    /**
     * Take a music this booklet holds on its own back out, with every row of it.
     */
    public function removeAddedMusic(int $addedMusicId): void
    {
        $this->authorize('update', $this->booklet);

        $music = $this->booklet->addedMusics()->find($addedMusicId);

        if (! $music instanceof BookletMusic) {
            return;
        }

        $runs = app(BookletJoins::class)->runs($this->booklet);

        app(PlanOrder::class)->removeAddedMusic($this->booklet, $this->outline, $music);

        $this->settleJoins($runs);

        $this->forgetEntries();
    }

    /**
     * Add a paragraph of instructions — words the booklet says rather than sings.
     *
     * Words belong to the moment they introduce, so a paragraph is written into
     * the plan like everything else: at the head of a slot, at the head of one of
     * its musics, or straight after a row already standing there. Given none of
     * those, it opens the booklet.
     *
     * Words that open the booklet are almost always its name, so a paragraph
     * written as its very first row starts off holding the title as a heading —
     * unless the booklet opens with words already, in which case whatever they
     * are is the opening it has, and the new paragraph starts empty like any
     * other.
     *
     * Words asked for under a score are there to go with it, so they start off
     * joined to it.
     */
    public function addText(?int $slotPlanId = null, ?int $assignmentId = null, ?int $afterEntryId = null, ?int $addedMusicId = null, bool $quote = false): void
    {
        $this->authorize('update', $this->booklet);

        $added = app(PlanScoreToggle::class)->addedMusicOf($this->booklet, $addedMusicId);
        $assignment = $added === null ? $this->assignmentInPlan($assignmentId) : null;
        $slotPlanId = $added !== null
            ? $added->music_plan_slot_plan_id
            : ($assignment?->music_plan_slot_plan_id ?? $this->slotInPlan($slotPlanId));

        $tree = $this->outline;
        $order = $this->outlineIds();
        $at = app(PlanOutline::class)->insertIndex(
            $tree,
            $slotPlanId,
            $assignment?->id,
            in_array($afterEntryId, $order, true) ? $afterEntryId : null,
            $added?->id,
        );

        $above = $this->entries->firstWhere('id', $afterEntryId);

        $entry = $this->booklet->entries()->create([
            'quote' => $quote ? QuoteFields::DEFAULTS : null,
            'text' => ! $quote && $added === null && $this->opensTheBooklet($at, $slotPlanId, $assignment?->id, $order)
                ? '# '.Str::ucfirst($this->booklet->title)
                : '',
            'music_plan_slot_assignment_id' => $assignment?->id,
            'music_plan_slot_plan_id' => $slotPlanId,
            'added_music_id' => $added?->id,
            'joins_previous' => $above instanceof BookletScore && ! $above->isText(),
            'sequence' => (int) $this->booklet->entries()->max('sequence') + 1,
        ]);

        $this->openedTextId = $entry->id;

        app(PlanOrder::class)->insert($this->booklet, $tree, $entry->id, $at);

        $this->forgetEntries();
    }

    /**
     * Whether a paragraph about to be written is the one that opens the booklet:
     * the very first row, belonging to no slot and no music, of a booklet whose
     * own opening words have not been written yet.
     *
     * Only the first row is asked about, and only whether it is the booklet
     * speaking for itself. Words at the head of the first slot are that slot's
     * — the booklet is still nameless above them — and words further down say
     * nothing about how it opens, wherever in the plan they stand.
     *
     * @param  list<int>  $order  the rows as they are printed, before this one
     */
    private function opensTheBooklet(int $at, ?int $slotPlanId, ?int $assignmentId, array $order): bool
    {
        if ($at !== 0 || $slotPlanId !== null || $assignmentId !== null) {
            return false;
        }

        $first = $order === [] ? null : $this->entries->firstWhere('id', $order[0]);

        if (! $first instanceof BookletScore) {
            return true;
        }

        return ! $first->isText()
            || $first->music_plan_slot_plan_id !== null
            || $first->music_plan_slot_assignment_id !== null
            || $first->added_music_id !== null;
    }

    /**
     * A row changed something it prints.
     *
     * A row keeps itself; what the pages look like is put together from the
     * whole booklet, which only this knows how to do.
     */
    #[On('booklet-entry-changed')]
    public function entryChanged(): void
    {
        $this->forgetEntries();
    }

    /**
     * Turn the slot's name on or off in the printout.
     *
     * The switch sits in the plan beside the name it governs, but the name is
     * spoken by one row — whichever opens the slot — so the choice is stored on
     * that row. The plan hands its id in; this only has to be sure it is one of
     * the booklet's own.
     */
    public function toggleSlotName(int $entryId): void
    {
        $this->toggleHeadingLine($entryId, 'show_slot');
    }

    /**
     * Turn a music's own name on or off, the same way — stored on the row that
     * opens the music, whether that row is a score or a paragraph.
     */
    public function toggleMusicName(int $entryId): void
    {
        $this->toggleHeadingLine($entryId, 'show_music_title');
    }

    /**
     * Turn off — or back on — the collections the music can be looked up in,
     * kept on the row that opens the music like the names above it.
     */
    public function toggleMusicCollections(int $entryId): void
    {
        $this->toggleHeadingLine($entryId, 'show_collections');
    }

    private function toggleHeadingLine(int $entryId, string $column): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->find($entryId);

        if (! $entry instanceof BookletScore) {
            return;
        }

        $entry->update([$column => ! $entry->{$column}]);

        $this->forgetEntries();
    }

    /**
     * Put a score in once more, behind whatever is sung after it — an antiphon
     * that comes back when the psalm is over.
     */
    public function repeatEntry(int $entryId): void
    {
        $this->authorize('update', $this->booklet);

        $runs = app(BookletJoins::class)->runs($this->booklet);

        if (app(PlanScoreRepeat::class)->repeat($this->booklet, Auth::user(), $entryId)) {
            $this->settleJoins($runs);
            $this->forgetEntries();
        }
    }

    public function removeEntry(int $entryId): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->find($entryId);

        if (! $entry instanceof BookletScore) {
            return;
        }

        $runs = app(BookletJoins::class)->runs($this->booklet);

        app(PlanOrder::class)->remove($this->booklet, $this->outline, [$entry->id]);

        $this->settleJoins($runs);

        $this->forgetEntries();
    }

    /**
     * Move one row past the one beside it, inside the music — or the slot, or
     * the booklet itself — that it belongs to.
     */
    public function move(int $entryId, int $direction): void
    {
        $this->moveNode('entry', $entryId, $direction);
    }

    /**
     * Move a whole slot, and everything the booklet takes from it, past the slot
     * beside it.
     *
     * This is the one place the booklet is allowed to disagree with the plan
     * about order — the extra songs sung at the end of the plan, printed at the
     * front of the booklet — and it is the only ordering that crosses a slot.
     */
    public function moveSlot(int $slotPlanId, int $direction): void
    {
        $this->moveNode('slot', $slotPlanId, $direction);
    }

    /**
     * Move one music, and every score of it, past the music beside it — inside
     * its own slot and no further.
     */
    public function moveMusic(int $assignmentId, int $direction): void
    {
        $this->moveNode('music', $assignmentId, $direction);
    }

    /**
     * Move a music only this booklet holds — across whole slots, when it stands
     * between them, which is how one added at the end is put in its place.
     */
    public function moveAddedMusic(int $addedMusicId, int $direction): void
    {
        $this->moveNode('added', $addedMusicId, $direction);
    }

    /**
     * Nothing may leave the thing it belongs to, so a move is made on the tree
     * and not on the list: the outline swaps two of one container's children and
     * hands back the printed order that follows from it.
     */
    private function moveNode(string $kind, int $id, int $direction): void
    {
        $this->authorize('update', $this->booklet);

        $runs = app(BookletJoins::class)->runs($this->booklet);

        if (app(PlanOrder::class)->move($this->booklet, $kind, $id, $direction, $this->outline)) {
            $this->settleJoins($runs);
            $this->forgetEntries();
        }
    }

    /**
     * The printed order the tree now reads out.
     *
     * Every change is made against this rather than against the sequences, which
     * is what keeps the printed order and the plan the pane draws in step.
     *
     * @return list<int>
     */
    private function outlineIds(): array
    {
        return app(PlanOutline::class)->flatten($this->outline);
    }

    /**
     * Put the booklet back into the order the plan reads it in.
     *
     * A booklet made before the pane was the plan — or one whose plan has been
     * rearranged since — can hold an order no tree could produce, and the pages
     * are printed from the sequences rather than from the tree. So the two are
     * squared up when the editor is opened, and only if they differ.
     */
    private function normalizeOrder(): void
    {
        $runs = app(BookletJoins::class)->runs($this->booklet);

        if (app(PlanOrder::class)->normalize($this->booklet, $this->outline, $this->entries->pluck('id')->all())) {
            app(BookletJoins::class)->settle($this->booklet, $runs);
            $this->forget();
        }
    }

    /**
     * Keep joined rows with the rows they were joined to, and tell the ones that
     * changed: a row is left alone when the booklet redraws, so its switch would
     * otherwise go on showing what it was.
     *
     * @param  array<int, int>  $runs  BookletJoins::runs() from before the change
     */
    private function settleJoins(array $runs): void
    {
        foreach (app(BookletJoins::class)->settle($this->booklet, $runs) as $entryId) {
            $this->dispatch("booklet-entry-joins-changed.{$entryId}");
        }
    }

    /**
     * Store one score's hand-made adjustments for this booklet.
     *
     * Sanitised against BookletSettingFields rather than trusted: the bucket is
     * arbitrary JSON from a browser, and it is replayed into a renderer.
     *
     * Renderless, for the same reason as a geometry knob: the panels answer
     * from the browser's own copy of the overrides, and the pages are drawn
     * from the payload that is dispatched.
     *
     * @param  array<string, mixed>  $override
     */
    public function saveOverride(int $entryId, array $override): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->with('score')->find($entryId);

        if (! $entry instanceof BookletScore) {
            return;
        }

        $clean = BookletSettingFields::sanitize(self::overrideFormat($entry), $override);

        $entry->update(['settings_override' => $clean === [] ? null : $clean]);

        $this->forgetEntries();

        $this->skipRender();
    }

    /**
     * Add one of the score's own sections to this row, at the end — which is
     * also how a refrain sung after every stanza is made: adding the same
     * section again.
     */
    public function addSection(int $entryId, int $sectionNumber): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->with('score')->find($entryId);

        if (! $entry instanceof BookletScore || $entry->score === null) {
            return;
        }

        if (! ScoreSections::has($entry->score->content, $sectionNumber, $entry->score->format)) {
            return;
        }

        $this->writeSections($entry, [...($entry->sections ?? []), $sectionNumber]);
    }

    /**
     * Take one chosen reference back out, by its position in the row's own
     * list — not by the section number, since a number may be chosen more
     * than once.
     */
    public function removeSection(int $entryId, int $position): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->find($entryId);

        if (! $entry instanceof BookletScore || ! is_array($entry->sections)) {
            return;
        }

        if (! array_key_exists($position, $entry->sections)) {
            return;
        }

        $sections = $entry->sections;
        unset($sections[$position]);

        $this->writeSections($entry, array_values($sections));
    }

    /**
     * Swap one chosen reference past the one beside it — the up/down arrows
     * the rows already use for entries, not drag and drop.
     */
    public function moveSection(int $entryId, int $position, int $direction): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->find($entryId);

        if (! $entry instanceof BookletScore || ! is_array($entry->sections)) {
            return;
        }

        $sections = $entry->sections;
        $target = $position + $direction;

        if (! array_key_exists($position, $sections) || ! array_key_exists($target, $sections)) {
            return;
        }

        [$sections[$position], $sections[$target]] = [$sections[$target], $sections[$position]];

        $this->writeSections($entry, $sections);
    }

    /** Back to the whole score, as written. */
    public function clearSections(int $entryId): void
    {
        $this->authorize('update', $this->booklet);

        $entry = $this->booklet->entries()->find($entryId);

        if (! $entry instanceof BookletScore) {
            return;
        }

        $this->writeSections($entry, []);
    }

    private function writeSections(BookletScore $entry, array $sections): void
    {
        $entry->update(['sections' => $sections === [] ? null : array_values($sections)]);

        $this->forgetEntries();

        // EntryRow keeps its own copy of the entry and is left alone when
        // this component redraws — see its own docblock — so the chip list
        // it draws from $entry->sections would otherwise go stale until the
        // page is reloaded.
        $this->dispatch("booklet-entry-sections-changed.{$entry->id}");
    }

    /**
     * Which set of knobs a row answers to.
     *
     * A score engraved from source answers to its format's; an uploaded one has
     * no format and answers to the single knob a picture has; a paragraph of
     * words answers to the two the booklet would otherwise set for it, and bars
     * written straight into the booklet to the format they are written in.
     */
    public static function overrideFormat(BookletScore $entry): ?string
    {
        if ($entry->isText()) {
            return $entry->text_format?->value ?? 'text';
        }

        return $entry->score?->format?->value ?? 'file';
    }

    public function resetOverride(int $entryId): void
    {
        $this->saveOverride($entryId, []);
    }

    public function render(): IlluminateView
    {
        return view('livewire.pages.booklet-editor');
    }

    /**
     * The assignment, but only when it really belongs to this booklet's plan —
     * a heading is read by whoever holds the booklet, and must not be borrowed
     * from someone else's service.
     */
    private function assignmentInPlan(?int $assignmentId): ?MusicPlanSlotAssignment
    {
        if ($assignmentId === null || $this->booklet->music_plan_id === null) {
            return null;
        }

        return MusicPlanSlotAssignment::query()
            ->where('id', $assignmentId)
            ->whereHas('musicPlanSlotPlan', fn ($query) => $query->where('music_plan_id', $this->booklet->music_plan_id))
            ->first();
    }

    /**
     * The slot, but only when it really belongs to this booklet's plan — for the
     * same reason the assignment is checked, and against the same plan.
     */
    private function slotInPlan(?int $slotPlanId): ?int
    {
        if ($slotPlanId === null || $this->booklet->music_plan_id === null) {
            return null;
        }

        return MusicPlanSlotPlan::query()
            ->where('id', $slotPlanId)
            ->where('music_plan_id', $this->booklet->music_plan_id)
            ->value('id');
    }

    /**
     * Throw away everything read off the booklet, so the next question about it
     * is asked of the database.
     */
    private function forget(): void
    {
        $this->booklet->unsetRelation('entries');
        unset($this->entries, $this->entrySources, $this->renderPayload, $this->chosenFiles, $this->scorePreview, $this->headings, $this->outline);
    }

    /**
     * Hand the browser a fresh picture of the booklet.
     *
     * Pushed rather than pulled: the payload is a computed property, which lives
     * only on the server, so there is nothing for the Alpine half to read back.
     * Sending it on each change also keeps the score content out of every
     * request body, which is where it would end up if this were public state.
     */
    private function forgetEntries(): void
    {
        $this->forget();

        $this->dispatch(
            'booklet-updated',
            payload: $this->renderPayload,
            geometry: $this->geometry,
            impositions: $this->impositions,
            pageSize: $this->pageSize,
        );
    }
}
