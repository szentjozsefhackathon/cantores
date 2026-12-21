<?php

use App\Enums\BookletPageSize;
use App\Livewire\LoanLinks;
use App\Livewire\Pages\BookletEditor;
use App\Livewire\Pages\BookletLoanView;
use App\Livewire\Pages\Loans;
use App\Models\Booklet;
use App\Models\BookletScore;
use App\Models\Loan;
use App\Models\Score;
use App\Models\ScoreFile;
use App\Models\ScorePublication;
use App\Models\User;
use App\Services\LoanAccessService;
use App\Services\LoanKeepingService;
use App\Services\ScoreFileStorage;
use App\Support\BookletSettingFields;
use App\Support\BookletStyles;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

/**
 * Handing the booklet to the band.
 *
 * The link is a Loan like every other on the site, so what it reaches is derived
 * from it on every request rather than minted onto anything: recalling it closes
 * the pages and the systems under them at once. What it must never do is reach
 * further than the handout — a booklet link opens the scores in the booklet, and
 * nothing else its owner happens to own.
 */

// What the link opens, not who may open it — the Turnstile gate is tested apart.
beforeEach(function () {
    passHumanCheck();
});

function sharedBooklet(User $owner, ?Score $score = null): array
{
    $booklet = Booklet::factory()->create(['user_id' => $owner->id]);

    if ($score instanceof Score) {
        BookletScore::factory()->create([
            'booklet_id' => $booklet->id,
            'score_id' => $score->id,
            'sequence' => 1,
        ]);
    }

    return [$booklet, Loan::factory()->of($booklet)->create()];
}

it('mints a link from the editor and recalls it again', function () {
    $user = User::factory()->create();
    $booklet = Booklet::factory()->create(['user_id' => $user->id]);

    actingAs($user);

    $component = Livewire::test(LoanLinks::class, ['lendable' => $booklet])
        ->call('lend');

    $loan = $booklet->liveLoans()->sole();

    $component->assertSee(route('booklet.loan', ['token' => $loan->token]));

    $component->call('recall', $loan->id)
        ->assertDontSee(route('booklet.loan', ['token' => $loan->token]));

    expect($booklet->fresh()->loanToken())->toBeNull();
});

it('refuses to lend somebody elses booklet', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $booklet = Booklet::factory()->create(['user_id' => $owner->id]);

    actingAs($stranger);

    Livewire::test(BookletEditor::class, ['booklet' => $booklet])->assertForbidden();
});

it('opens the booklet to a guest holding the link', function () {
    $owner = User::factory()->create(['name' => 'Kántor']);
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [$booklet, $loan] = sharedBooklet($owner, $score);

    get(route('booklet.loan', ['token' => $loan->token]))
        ->assertOk()
        ->assertSee($booklet->title);
});

it('returns 404 for an unknown, revoked or wrongly typed token', function () {
    $owner = User::factory()->create();
    [, $loan] = sharedBooklet($owner);

    get(route('booklet.loan', ['token' => 'nonexistenttoken12345678901234']))->assertNotFound();

    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    $scoreLoan = Loan::factory()->of($score)->create();

    // A score's own token is not a booklet token, however live it is.
    get(route('booklet.loan', ['token' => $scoreLoan->token]))->assertNotFound();

    $loan->revoke();

    get(route('booklet.loan', ['token' => $loan->token]))->assertNotFound();
});

// The whole point of a link rather than a PDF: the leader writes the second verse
// in during the rehearsal, and the band has it without a new file being sent.
it('shows the booklet as it stands now, not as it stood when the link was made', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [$booklet, $loan] = sharedBooklet($owner);

    $view = Livewire::test(BookletLoanView::class, ['token' => $loan->token]);

    expect($view->get('entries'))->toBeEmpty();

    BookletScore::factory()->create([
        'booklet_id' => $booklet->id,
        'score_id' => $score->id,
        'sequence' => 1,
    ]);
    $booklet->update(['title' => 'Vasárnapi füzet']);

    $view->call('reload')
        ->assertSet('title', 'Vasárnapi füzet')
        ->assertDispatched('booklet-updated');

    expect($view->get('entries'))->toHaveCount(1)
        ->and($view->get('entries')[0]['kind'])->toBe('score');
});

// The reader has the editor's problem in a worse place: Alpine rebuilds any
// component whose x-data attribute it sees change, and reading the booklet again
// rewrote it — so the button that fetches the second verse laid every score out
// twice on a phone in the middle of a rehearsal. See the editor's own test.
it('keeps the booklet out of the attributes Alpine watches, so a reload cannot rebuild the reader', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [$booklet, $loan] = sharedBooklet($owner);

    $view = Livewire::test(BookletLoanView::class, ['token' => $loan->token]);

    $before = alpineDirectivesOf($view->html());

    expect($before)->toHaveKey('x-data');

    BookletScore::factory()->create([
        'booklet_id' => $booklet->id,
        'score_id' => $score->id,
        'sequence' => 1,
    ]);

    $view->call('reload');

    expect(alpineDirectivesOf($view->html()))->toBe($before)
        ->and($view->html())->toContain('data-booklet-config');
});

// The reader is entitled by the link, not by an account: a guest gets the private
// score in the booklet, because that is what the cantor lent them.
it('draws a private score to a guest on the link, and stops when it is recalled', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [, $loan] = sharedBooklet($owner, $score);

    $view = Livewire::test(BookletLoanView::class, ['token' => $loan->token]);

    expect($view->get('entries'))->toHaveCount(1)
        ->and($view->get('entries')[0]['content'])->toBe($score->content);

    $loan->revoke();

    Livewire::test(BookletLoanView::class, ['token' => $loan->token])->assertNotFound();
});

// A booklet is only ever a route to what it prints. Everything else its owner owns
// stays behind the link, which is why the loan chain answers with the entries
// rather than with the owner's library.
it('reaches only the scores the booklet actually prints', function () {
    $owner = User::factory()->create();
    $printed = Score::factory()->abc()->create(['user_id' => $owner->id]);
    $unprinted = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [, $loan] = sharedBooklet($owner, $printed);

    $reached = app(LoanAccessService::class)->scoreIdsFor($loan);

    expect($reached)->toContain($printed->id)
        ->and($reached)->not->toContain($unprinted->id);
});

// A score the cantor borrowed travels with the handout only while their own right
// to it holds — the same rule a lent folder follows.
it('stops passing on a borrowed score once the loan behind it is recalled', function () {
    $lender = User::factory()->create();
    $cantor = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $lender->id]);

    $behind = Loan::factory()->of($score)->create();
    app(LoanKeepingService::class)->keep($behind, $cantor);

    [, $loan] = sharedBooklet($cantor, $score);

    expect(app(LoanAccessService::class)->scoreIdsFor($loan))->toContain($score->id);

    $behind->revoke();

    expect(app(LoanAccessService::class)->scoreIdsFor($loan))->not->toContain($score->id);
});

it('serves an uploaded system through the link, and refuses one the booklet does not print', function () {
    Storage::fake('private');

    $owner = User::factory()->create();
    $printed = Score::factory()->linksOnly()->create(['user_id' => $owner->id]);
    $file = ScoreFile::factory()->banded()->create(['score_id' => $printed->id]);

    $elsewhere = Score::factory()->linksOnly()->create(['user_id' => $owner->id]);
    ScorePublication::factory()->approved()->create(['score_id' => $elsewhere->id]);
    $otherFile = ScoreFile::factory()->banded()->create(['score_id' => $elsewhere->id]);

    app(ScoreFileStorage::class)->put($file->stripPath(1, 1), 'strip bytes');
    app(ScoreFileStorage::class)->put($otherFile->stripPath(1, 1), 'strip bytes');

    [, $loan] = sharedBooklet($owner, $printed);

    get(route('booklet.loan.strip', [
        'token' => $loan->token, 'scoreFile' => $file->id, 'page' => 1, 'index' => 1,
    ]))->assertOk()->assertHeader('Content-Type', 'image/png');

    // Published, so the reader could read it elsewhere — but this link is a
    // handout, and it opens the handout.
    get(route('booklet.loan.strip', [
        'token' => $loan->token, 'scoreFile' => $otherFile->id, 'page' => 1, 'index' => 1,
    ]))->assertNotFound();
});

it('serves an engraved page through the link and stops at the recall', function () {
    Storage::fake('private');

    $owner = User::factory()->create();
    $score = Score::factory()->linksOnly()->create(['user_id' => $owner->id]);
    $file = ScoreFile::factory()->vector()->create(['score_id' => $score->id]);

    app(ScoreFileStorage::class)->put($file->pageVectorPath(1), gzencode('<svg xmlns="http://www.w3.org/2000/svg"/>'));

    [, $loan] = sharedBooklet($owner, $score);

    $url = route('booklet.loan.score-page', [
        'token' => $loan->token, 'scoreFile' => $file->id, 'page' => 1,
    ]);

    get($url)->assertOk()->assertHeader('Content-Type', 'image/svg+xml');

    $loan->revoke();

    get($url)->assertNotFound();
});

// The reader draws the uploaded systems too, so the payload has to address them
// through the token rather than through the owner's own routes, which would 403.
it('addresses uploaded systems through the token it was read on', function () {
    Storage::fake('private');

    $owner = User::factory()->create();
    $score = Score::factory()->linksOnly()->create(['user_id' => $owner->id]);
    $file = ScoreFile::factory()->banded()->create(['score_id' => $score->id]);
    [, $loan] = sharedBooklet($owner, $score);

    $entries = Livewire::test(BookletLoanView::class, ['token' => $loan->token])->get('entries');

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['kind'])->toBe('file')
        ->and($entries[0]['strips'][0]['url'])->toContain('/b/'.$loan->token.'/strip/');
});

// The two views are one document. Whatever the editor would print, the link shows.
it('gives the reader the same pages the editor draws', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [$booklet, $loan] = sharedBooklet($owner, $score);

    actingAs($owner);
    $editing = Livewire::test(BookletEditor::class, ['booklet' => $booklet])->get('renderPayload');

    auth()->logout();
    $reading = Livewire::test(BookletLoanView::class, ['token' => $loan->token])->get('entries');

    expect($reading)->toEqual($editing);
});

// The editor's own menu, posting to the link's own address: a reader has no
// business with the owner's route, which would refuse them.
it('offers the reader the editors ways of printing the booklet', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [$booklet, $loan] = sharedBooklet($owner, $score);

    $view = Livewire::test(BookletLoanView::class, ['token' => $loan->token])
        ->assertSee(__('Download PDF'))
        ->assertSeeHtml('exportPdf(\'full\')')
        ->assertSeeHtml('exportPdf(\'two_up\')')
        ->assertSeeHtml('exportPdf(\'booklet\')')
        ->assertSet('impositions', ['full', 'two_up', 'booklet'])
        ->assertDontSee('/booklets/'.$booklet->id.'/export-pdf');

    // The cantor moves to A4, and the refresh takes the imposed two away.
    $booklet->update(['page_size' => BookletPageSize::A4]);

    $view->call('reload')
        ->assertDispatched('booklet-updated', impositions: ['full'], pageSize: 'a4');
});

const SHARED_PAGE_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 559.37 793.7"></svg>';

it('prints the booklet for a guest on the link, and stops when it is recalled', function () {
    [$booklet, $loan] = sharedBooklet(User::factory()->create());
    $booklet->update(['title' => 'Adventi füzet']);

    fakeConverter();

    $url = route('booklet.loan.export-pdf', ['token' => $loan->token]);

    postJson($url, ['pages' => [SHARED_PAGE_SVG], 'imposition' => 'two_up'])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="adventi-fuzet.a5.two-up.cantores.hu.pdf"');

    $booklet->update(['page_size' => BookletPageSize::A4]);

    postJson($url, ['pages' => [SHARED_PAGE_SVG], 'imposition' => 'two_up'])
        ->assertJsonValidationErrors('imposition');

    $loan->revoke();

    postJson($url, ['pages' => [SHARED_PAGE_SVG]])->assertNotFound();
});

it('puts an engraved page into the readers pdf only where the booklet prints it', function () {
    Storage::fake('private');

    $owner = User::factory()->create();
    $files = collect(['printed', 'elsewhere'])->mapWithKeys(function (string $name) use ($owner): array {
        $score = Score::factory()->linksOnly()->create(['user_id' => $owner->id]);
        $file = ScoreFile::factory()->vector()->create(['score_id' => $score->id]);

        app(ScoreFileStorage::class)->put(
            $file->pageVectorPath(1),
            gzencode('<svg xmlns="http://www.w3.org/2000/svg"><circle class="'.$name.'"/></svg>'),
        );

        return [$name => $file];
    });

    // Published, so anybody may read it, but not in this handout.
    ScorePublication::factory()->approved()->create(['score_id' => $files['elsewhere']->score_id]);

    [, $loan] = sharedBooklet($owner, $files['printed']->score);

    $seen = [];
    fakeConverter(function (array $svgs) use (&$seen): void {
        $seen = $svgs;
    });

    $page = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 559 793">'
        .$files->map(fn (ScoreFile $file): string => '<g data-score-page="'.$file->id.'" data-page="1" data-rect="0 0 10 10"/>')->implode('')
        .'</svg>';

    postJson(route('booklet.loan.export-pdf', ['token' => $loan->token]), ['pages' => [$page]])->assertOk();

    expect($seen[0])->toContain('class="printed"')
        ->and($seen[0])->not->toContain('class="elsewhere"');
});

// The bar's title cell is the one that flexes, so anything that appears in the
// row beside it is taken out of the booklet's name — and the whole bar slides.
it('keeps the toolbar spinner in the row whether or not it is spinning', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [, $loan] = sharedBooklet($owner, $score);

    $html = get(route('booklet.loan', ['token' => $loan->token]))->assertOk()->getContent();

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    $bar = $xpath->query('//*[contains(@class, "sticky")]')->item(0);
    $spinner = $xpath->query('.//*[@role="status"]', $bar)->item(0);

    expect($spinner)->not->toBeNull()
        // Faded rather than removed: x-show would take its width back out of the row.
        ->and($spinner->getAttribute('x-show'))->toBe('')
        ->and($spinner->getAttribute('x-bind:class'))->toContain('opacity-0')
        ->and($spinner->getAttribute('class'))->toContain('shrink-0');
});

// As in the editor: a notice that holds a block of its own pushes the booklet
// down while it is there and pulls it back up the moment the pages are drawn.
it('floats the laying-out notice over the pages rather than in the flow', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [, $loan] = sharedBooklet($owner, $score);

    $html = get(route('booklet.loan', ['token' => $loan->token]))->assertOk()->getContent();

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    $badge = $xpath->query('//*[@x-show="!ready"][contains(., "'.__('Laying out…').'")]')->item(0);

    expect($badge)->not->toBeNull()
        ->and($badge->getAttribute('class'))->toContain('absolute')
        ->and($badge->getAttribute('class'))->toContain('pointer-events-none');

    // An overlay needs something to be positioned against.
    $anchor = $xpath->query('ancestor::*[contains(@class, "relative")][1]', $badge)->item(0);

    expect($anchor)->not->toBeNull()
        ->and($xpath->query('.//*[@x-ref="pages"]', $anchor)->length)->toBe(1);
});

// The reader's toolbar is not the editor's. A cantor at a desk is fitting a pile
// of scores onto A5; a musician is holding a phone at a music stand with one
// hand, and everything about the page — its width, the face, the numbers behind
// the knobs — is either the screen's business or settled once at the top.
it('offers the reader a few knobs on a score rather than the cantors whole panel', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [, $loan] = sharedBooklet($owner, $score);

    $panels = Livewire::test(BookletLoanView::class, ['token' => $loan->token])->instance()->panels();

    expect(array_column($panels['abc'], 'key'))->toBe(['abcLyricSize', 'abcTranspose', 'abcChordSize', 'abcHideChords'])
        ->and(array_column($panels['gabc'], 'key'))->toBe(['lyricSize'])
        ->and(array_column($panels['chordpro'], 'key'))->toBe(['chordproFontSize', 'chordproTranspose', 'chordproHideChords'])
        ->and(array_column($panels['aretino'], 'key'))->toBe(['aretinoLyricSize'])
        ->and(array_column($panels['file'], 'key'))->toBe(['fileZoom']);

    $keys = collect($panels)->flatten(1)->pluck('key')->all();

    expect($keys)->not->toContain('abcPageWidth', 'gabcLayoutWidth', 'aretinoStaffWidth')
        ->and($keys)->not->toContain('abcLyricFont', 'lyricFont', 'chordproFontFamily', 'aretinoTextFont');

    // A size is a size wherever it came from, and the step it moves by is not
    // decided here: the four formats store type in four different units, so the
    // reader's half point is converted into each knob's own unit client-side.
    // What a semitone and a picture's scale are worth is not a matter of type,
    // and those keep the step the panel names.
    expect(collect($panels['abc'])->firstWhere('key', 'abcLyricSize'))
        ->role->toBe('size')
        ->and(collect($panels['abc'])->firstWhere('key', 'abcTranspose'))
        ->role->toBe('transpose')
        ->step->toBe(1)
        ->and(collect($panels['abc'])->firstWhere('key', 'abcChordSize'))
        ->role->toBe('size')
        ->step->toBe(0.05)
        ->and(collect($panels['abc'])->firstWhere('key', 'abcHideChords'))
        ->role->toBe('toggle')
        ->and(collect($panels['chordpro'])->firstWhere('key', 'chordproHideChords'))
        ->role->toBe('toggle')
        ->and(collect($panels['file'])->firstWhere('key', 'fileZoom'))
        ->step->toBe(0.05);
});

// A booklet sets its scores in about ten and a half points, and exsurge counts a
// lyric size in three thirteenths of a pixel — so a chant arrives at 3.2 with a
// knob whose floor used to be 4, pinned at the bottom and jumping to thirteen
// points on the first press of bigger.
it('lets a reader take a chant below the size the booklet set it in', function () {
    $panel = collect(BookletSettingFields::readerPanelFor('gabc'))->firstWhere('key', 'lyricSize');

    // 10.5pt is 14px, and gabcLyricSizeForPt() takes three thirteenths of that.
    $bookletSize = 10.5 * 96 / 72 * 3 / 13;

    expect((float) $panel['min'])->toBeLessThan($bookletSize);
});

// One button, and it takes the whole scrolling booklet: what a phone on a music
// stand is short of is the browser's bars and the site's own menu, not a way to
// blow up one engraving at a time.
it('offers one full screen for the whole booklet', function () {
    $owner = User::factory()->create();
    $booklet = Booklet::factory()->create(['user_id' => $owner->id]);

    foreach ([1, 2] as $sequence) {
        BookletScore::factory()->create([
            'booklet_id' => $booklet->id,
            'score_id' => Score::factory()->abc()->create(['user_id' => $owner->id])->id,
            'sequence' => $sequence,
        ]);
    }

    $loan = Loan::factory()->of($booklet)->create();

    $html = get(route('booklet.loan', ['token' => $loan->token]))->assertOk()->getContent();

    expect(substr_count($html, 'aria-label="'.__('Full screen').'"'))->toBe(1)
        ->and(substr_count($html, 'aria-label="'.__('Leave full screen').'"'))->toBe(1)
        // The two scores are each still adjustable, so the count above is about
        // the full screen alone.
        ->and(substr_count($html, 'aria-label="'.__('Adjust this score').'"'))->toBe(2);
});

// A landscape tablet is a music stand too, so the reader takes the screen's
// whole width, and a score's one button sits over its corner rather than in a
// heading row that says nothing the score does not.
it('fills the width and lays the score button over the engraving', function () {
    $owner = User::factory()->create();
    $booklet = Booklet::factory()->create(['user_id' => $owner->id]);

    BookletScore::factory()->create([
        'booklet_id' => $booklet->id,
        'score_id' => Score::factory()->abc()->create(['user_id' => $owner->id])->id,
        'sequence' => 1,
    ]);

    $loan = Loan::factory()->of($booklet)->create();

    $html = get(route('booklet.loan', ['token' => $loan->token]))->assertOk()->getContent();

    expect($html)->not->toContain('max-w-3xl')
        ->and($html)->toContain('absolute right-1 top-1 z-10');
});

it('takes its lending links with it when the booklet is deleted', function () {
    $owner = User::factory()->create();
    [$booklet, $loan] = sharedBooklet($owner);

    $booklet->delete();

    expect(Loan::query()->whereKey($loan->id)->exists())->toBeFalse();
});

// A link handed out months ago has to be findable and recallable somewhere other
// than the editor it was made in — which is the whole reason the lending centre
// exists, and why a booklet loan has to be a citizen of it rather than an
// "Unknown" row pointing at a score route.
it('lists the booklet link in the lending centre, under its own name', function () {
    $owner = User::factory()->create();
    $score = Score::factory()->abc()->create(['user_id' => $owner->id]);
    [$booklet, $loan] = sharedBooklet($owner, $score);

    $booklet->update(['title' => 'Pünkösdi füzet']);

    actingAs($owner);

    Livewire::test(Loans::class)
        ->call('selectTab', 'lent')
        ->assertSee('Pünkösdi füzet')
        ->assertSee(route('booklet.loan', ['token' => $loan->token]));
});

// A reader who could pick only a face would get that face's lyrics over the gaps
// the cantor's face wanted — the very fault a booklet's styles exist to prevent,
// put back on the reader's own screen. So the phone is handed whole styles.
it('offers the reader the three styles rather than a list of faces', function () {
    $owner = User::factory()->create();
    [$booklet, $loan] = sharedBooklet($owner);

    $booklet->update(BookletStyles::defaults('graduale'));

    $html = Livewire::test(BookletLoanView::class, ['token' => $loan->token])->html();

    // The table itself rides in the reader's config, so the phone can swap a
    // whole style without asking the server.
    expect($html)->toContain(e(json_encode(BookletStyles::typographies())))
        ->and($html)->toContain(__('Graduale'));

    foreach (BookletStyles::keys() as $style) {
        expect($html)->toContain('value="'.$style.'"');
    }

    // The gaps the style owns reach the phone with it, so the face and the
    // spacing that face needs can never come apart.
    expect($booklet->fresh()->geometry())->toMatchArray([
        'textFont' => 'EB Garamond',
        'abcLyricFirstSkip' => 1.4,
        'abcLyricSkip' => 0.8,
    ]);
});

it('reads a borrowed booklet outside the reader\'s own workspace', function () {
    $owner = User::factory()->create();
    [$booklet, $loan] = sharedBooklet($owner);

    actingAs(User::factory()->create());

    get(route('booklet.loan', ['token' => $loan->token]))
        ->assertOk()
        ->assertSee('data-reader-header', false)
        ->assertSee(route('dashboard'), false)
        ->assertDontSee('data-flux-sidebar', false);
});

it('gives a guest the booklet without any header', function () {
    $owner = User::factory()->create();
    [$booklet, $loan] = sharedBooklet($owner);

    get(route('booklet.loan', ['token' => $loan->token]))
        ->assertOk()
        ->assertDontSee('data-reader-header', false)
        ->assertDontSee('data-flux-sidebar', false);
});
