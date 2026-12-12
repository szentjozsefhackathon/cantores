<?php

use App\Livewire\Booklet\EntryRow;
use App\Livewire\Pages\BookletEditor;
use App\Livewire\Pages\ProjectionEditor;
use App\Livewire\Projection\SlideRow;
use App\Models\Booklet;
use App\Models\BookletScore;
use App\Models\Loan;
use App\Models\Projection;
use App\Models\ProjectionSlide;
use App\Models\User;
use App\Services\BookletRenderPayload;
use App\Services\ProjectionRenderPayload;
use App\Services\QuoteImageStore;
use App\Support\QuoteFields;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;

beforeEach(function () {
    Storage::fake('private');
    $this->user = User::factory()->create();
    $this->projection = Projection::factory()->create(['user_id' => $this->user->id]);
    $this->booklet = Booklet::factory()->create(['user_id' => $this->user->id]);
});

/** A picture as the store leaves it. */
function storedQuoteImage(User $owner): string
{
    return app(QuoteImageStore::class)->store(UploadedFile::fake()->image('foto.png', 60, 40), $owner);
}

it('adds a quote picture to a deck and to a booklet', function () {
    actingAs($this->user);

    Livewire::test(ProjectionEditor::class, ['projection' => $this->projection])->call('addText', null, null, null, null, true);
    Livewire::test(BookletEditor::class, ['booklet' => $this->booklet])->call('addText', null, null, null, null, true);

    expect($this->projection->entries()->sole()->isQuote())->toBeTrue()
        ->and($this->booklet->entries()->sole()->isQuote())->toBeTrue()
        ->and($this->booklet->entries()->sole()->text)->toBe('');
});

it('uploads a picture on a row and draws the row with it', function (string $component, string $document) {
    actingAs($this->user);

    $row = $document === 'projection'
        ? ProjectionSlide::factory()->quote()->create(['projection_id' => $this->projection->id])
        : BookletScore::factory()->quote()->create(['booklet_id' => $this->booklet->id]);

    Livewire::test($component, ['entry' => $row, 'writing' => true])
        ->set('picture', UploadedFile::fake()->image('foto.jpg', 60, 40))
        ->assertHasNoErrors()
        ->assertSeeHtml('data-quote-thumbnail')
        ->set('quote.layout', 'left')
        ->set('quote.citation', 'Jn 8,12');

    $row->refresh();
    Storage::disk('private')->assertExists($row->quote_image);

    $entry = $document === 'projection'
        ? app(ProjectionRenderPayload::class)->for($this->projection, $this->user)['entries'][0]
        : app(BookletRenderPayload::class)->for($this->booklet, $this->user)['entries'][0];

    expect($entry)->toMatchArray(['kind' => 'quote', 'text' => 'Én vagyok a világ világossága.'])
        ->and($entry['quote'])->toMatchArray(['layout' => 'left', 'citation' => 'Jn 8,12']);

    get($entry['pictureUrl'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
})->with([
    'deck' => [SlideRow::class, 'projection'],
    'booklet' => [EntryRow::class, 'booklet'],
]);

it('refuses a file that is no picture', function () {
    actingAs($this->user);
    $row = ProjectionSlide::factory()->quote()->create(['projection_id' => $this->projection->id]);

    Livewire::test(SlideRow::class, ['entry' => $row])
        ->set('picture', UploadedFile::fake()->create('kotta.pdf', 10, 'application/pdf'))
        ->assertHasErrors('picture');

    expect($row->refresh()->quote_image)->toBeNull();
});

it('turns words into a quote picture and back', function () {
    actingAs($this->user);
    $row = ProjectionSlide::factory()->text('Szeress!')->create(['projection_id' => $this->projection->id]);

    $component = Livewire::test(SlideRow::class, ['entry' => $row])->set('textFormat', 'quote')->assertHasNoErrors();
    expect($row->refresh()->isQuote())->toBeTrue()->and($row->text)->toBe('Szeress!');

    $component->set('textFormat', '');
    expect($row->refresh()->isQuote())->toBeFalse()->and($row->text)->toBe('Szeress!');
});

it('keeps only settings it knows, within their bounds', function () {
    expect(QuoteFields::sanitize([
        'layout' => 'sideways', 'scale' => '99', 'font' => 'Comic Sans', 'shade' => '-4', 'italic' => true, 'evil' => 'x',
    ]))->toBe([...QuoteFields::DEFAULTS, 'scale' => 3, 'shade' => 0, 'italic' => true]);
});

it('does not let a stranger change or see a quote picture', function () {
    $slide = ProjectionSlide::factory()->quote(image: storedQuoteImage($this->user))->create(['projection_id' => $this->projection->id]);
    $entry = BookletScore::factory()->quote(image: storedQuoteImage($this->user))->create(['booklet_id' => $this->booklet->id]);
    $stranger = User::factory()->create();
    $theirs = Projection::factory()->create(['user_id' => $stranger->id]);

    actingAs($stranger);

    get(route('projections.quote-image', [$this->projection, $slide]))->assertForbidden();
    get(route('booklets.quote-image', [$this->booklet, $entry]))->assertForbidden();
    get(route('projections.quote-image', [$theirs, $slide]))->assertNotFound();

    Livewire::test(SlideRow::class, ['entry' => $slide])->call('removePicture')->assertForbidden();
});

it('shows the picture to whoever holds the booklets link, and no other booklets', function () {
    $image = storedQuoteImage($this->user);
    $entry = BookletScore::factory()->quote(image: $image)->create(['booklet_id' => $this->booklet->id]);
    $other = BookletScore::factory()->quote(image: $image)->create();
    $loan = Loan::factory()->for($this->booklet, 'lendable')->create(['user_id' => $this->user->id]);

    passHumanCheck();

    $payload = app(BookletRenderPayload::class)->for($this->booklet, null, $loan)['entries'][0];

    get($payload['pictureUrl'])->assertOk();
    get(route('booklet.loan.quote-image', [$loan->token, $other]))->assertNotFound();
});

it('carries a quote picture along when its document is duplicated', function () {
    $image = storedQuoteImage($this->user);
    ProjectionSlide::factory()->quote(image: $image)->create(['projection_id' => $this->projection->id]);
    BookletScore::factory()->quote(image: $image)->create(['booklet_id' => $this->booklet->id]);

    actingAs($this->user);

    foreach ([$this->projection, $this->booklet] as $document) {
        $copy = $document->duplicate()->entries()->sole();

        expect($copy->isQuote())->toBeTrue()->and($copy->quote_image)->toBe($image);
    }
});

it('sweeps up only old pictures that nothing shows', function () {
    $used = storedQuoteImage($this->user);
    ProjectionSlide::factory()->quote(image: $used)->create(['projection_id' => $this->projection->id]);
    Storage::disk('private')->put('quote-images/1/unused.jpg', 'x');

    artisan('cantores:prune-quote-images')->assertSuccessful();
    Storage::disk('private')->assertExists('quote-images/1/unused.jpg');

    $this->travel(2)->days();
    artisan('cantores:prune-quote-images')->assertSuccessful();

    Storage::disk('private')->assertMissing('quote-images/1/unused.jpg');
    Storage::disk('private')->assertExists($used);
});
