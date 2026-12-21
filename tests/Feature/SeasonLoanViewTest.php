<?php

use App\Enums\AttendanceStatus;
use App\Livewire\Pages\SeasonLoanView;
use App\Models\Booklet;
use App\Models\Loan;
use App\Models\Season;
use App\Models\SeasonAttendance;
use App\Models\SeasonEvent;
use App\Models\SeasonEventAttachment;
use App\Models\SeasonMember;
use App\Models\User;
use App\Services\SeasonSharingService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/**
 * The season on the link the choir gets: under each date, the names people wrote
 * there — their own or a friend's.
 */
beforeEach(function () {
    passHumanCheck();
});

/**
 * @return array{Season, Loan, SeasonEvent}
 */
function sharedSeasonWithEvent(): array
{
    $season = Season::factory()->create(['name' => 'Ferences Schola 2026-2027']);
    $loan = Loan::factory()->of($season)->create();
    $event = SeasonEvent::factory()->create(['season_id' => $season->id, 'name' => 'Éjféli mise']);

    return [$season, $loan, $event];
}

it('opens the season on its link', function () {
    [, $loan] = sharedSeasonWithEvent();

    get($loan->url())
        ->assertOk()
        ->assertSee('Ferences Schola 2026-2027')
        ->assertSee('Éjféli mise');
});

it('answers 404 for an unknown or recalled link', function () {
    [, $loan] = sharedSeasonWithEvent();
    $loan->revoke();

    get(route('season.loan', ['token' => $loan->token]))->assertNotFound();
    get(route('season.loan', ['token' => str_repeat('x', 32)]))->assertNotFound();
});

it('sends a guest to sign in when the link is for named people only', function () {
    $season = Season::factory()->create();
    $loan = Loan::factory()->of($season)->restrictedTo([User::factory()->create()])->create();

    get($loan->url())->assertRedirect(route('login'));
});

it('lets a guest write a name under a date, with a few words beside it', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', '  Kovács   Anna ')
        ->set('logNote', 'munkából, később')
        ->call('log', 'maybe')
        ->assertHasNoErrors()
        ->assertSet('loggingEventId', null)
        ->assertSee('Kovács Anna')
        ->assertSee('munkából, később');

    $member = SeasonMember::query()->sole();

    expect($member->name)->toBe('Kovács Anna')
        ->and($member->season_id)->toBe($season->id)
        ->and(SeasonAttendance::query()->sole())
        ->status->toBe(AttendanceStatus::Maybe)
        ->note->toBe('munkából, később');
});

it('writes a friend beside oneself and keeps both names at hand', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $rehearsal = SeasonEvent::factory()->create(['season_id' => $season->id]);

    $component = Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', 'Kovács Anna')
        ->call('log', 'no')
        ->call('openLog', $event->id)
        ->set('logName', 'Kovács Éva')
        ->call('log', 'yes');

    $anna = SeasonMember::query()->where('name', 'Kovács Anna')->sole();
    $eva = SeasonMember::query()->where('name', 'Kovács Éva')->sole();

    $component->assertSet('memberIds', [$anna->id, $eva->id])
        ->call('respond', $rehearsal->id, $eva->id, 'yes');

    expect($anna->attendances()->sole()->status)->toBe(AttendanceStatus::No)
        ->and($eva->attendances()->pluck('season_event_id')->all())->toEqualCanonicalizing([$event->id, $rehearsal->id]);
});

it('takes an answer back when it is pressed again', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $anna = SeasonMember::factory()->create(['season_id' => $season->id]);

    $component = Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('respond', $event->id, $anna->id, 'yes');

    expect(SeasonAttendance::query()->sole()->status)->toBe(AttendanceStatus::Yes);

    $component->call('respond', $event->id, $anna->id, 'yes');

    expect(SeasonAttendance::query()->count())->toBe(0);
});

it('keeps the words beside an answer when the answer changes, until they are cleared', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $anna = SeasonMember::factory()->create(['season_id' => $season->id]);
    $note = fn () => SeasonAttendance::query()->sole()->note;

    $component = Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('respond', $event->id, $anna->id, 'yes')
        ->call('annotate', $event->id, $anna->id, ' később  jön ')
        ->call('respond', $event->id, $anna->id, 'maybe');

    expect($note())->toBe('később jön');

    $component->call('annotate', $event->id, $anna->id, ' ');

    expect($note())->toBeNull();
});

it('writes under the existing member when the same name is typed in another case', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $anna = SeasonMember::factory()->create(['season_id' => $season->id, 'name' => 'Kovács Anna']);

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', 'kovács anna')
        ->call('log', 'yes')
        ->assertSet('memberIds', [$anna->id]);

    expect(SeasonMember::query()->count())->toBe(1);
});

it('asks for a name', function () {
    [, $loan, $event] = sharedSeasonWithEvent();

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', '   ')
        ->call('log', 'yes')
        ->assertHasErrors(['logName' => 'required']);

    expect(SeasonMember::query()->count())->toBe(0);
});

it('recognises the browser\'s names from its cookie, and no other season\'s', function () {
    [$season, $loan] = sharedSeasonWithEvent();
    [$anna, $eva] = SeasonMember::factory()->count(2)->create(['season_id' => $season->id]);
    $stranger = SeasonMember::factory()->create();

    Livewire::withCookie('season_member_'.$season->id, "{$eva->id},{$stranger->id},{$anna->id}")
        ->test(SeasonLoanView::class, ['token' => $loan->token])
        ->assertSet('memberIds', [$eva->id, $anna->id]);
});

it('stops offering a name without touching what was written under it', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $anna = SeasonMember::factory()->create(['season_id' => $season->id]);
    SeasonAttendance::factory()->create(['season_event_id' => $event->id, 'season_member_id' => $anna->id]);

    Livewire::withCookie('season_member_'.$season->id, (string) $anna->id)
        ->test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('forget', $anna->id)
        ->assertSet('memberIds', []);

    expect(SeasonAttendance::query()->count())->toBe(1);
});

it('recognises a signed-in member on any device, by the first name they wrote', function () {
    [, $loan, $event] = sharedSeasonWithEvent();
    $user = User::factory()->create();

    actingAs($user);

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', 'Kovács Anna')
        ->call('log', 'yes')
        ->call('openLog', $event->id)
        ->set('logName', 'Kovács Éva')
        ->call('log', 'yes');

    $anna = SeasonMember::query()->where('user_id', $user->id)->sole();

    expect($anna->name)->toBe('Kovács Anna');

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->assertSet('memberIds', [$anna->id]);
});

it('does not answer for another season\'s date or member', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $anna = SeasonMember::factory()->create(['season_id' => $season->id]);
    $foreignEvent = SeasonEvent::factory()->create();
    $stranger = SeasonMember::factory()->create();

    $component = Livewire::test(SeasonLoanView::class, ['token' => $loan->token]);

    expect(fn () => $component->call('respond', $foreignEvent->id, $anna->id, 'yes'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $component->call('respond', $event->id, $stranger->id, 'yes'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $component->call('openLog', $foreignEvent->id))->toThrow(ModelNotFoundException::class);

    expect(SeasonAttendance::query()->count())->toBe(0);
});

it('ignores an answer that is not one of the three', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $anna = SeasonMember::factory()->create(['season_id' => $season->id]);

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('respond', $event->id, $anna->id, 'definitely');

    expect(SeasonAttendance::query()->count())->toBe(0);
});

it('stops taking answers once the link is recalled', function () {
    [, $loan, $event] = sharedSeasonWithEvent();

    $component = Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', 'Kovács Anna');

    $loan->revoke();

    $component->call('log', 'yes')->assertNotFound();

    expect(SeasonMember::query()->count())->toBe(0);
});

it('shows the leader the choir\'s own page, with a way back to the editor', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $editor = route('seasons.edit', ['season' => $season->id]);

    get($loan->url())->assertDontSee($editor, false);

    actingAs($season->user);

    get($loan->url())->assertOk()->assertSee($editor, false);

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token])
        ->call('openLog', $event->id)
        ->set('logName', 'Kovács Anna')
        ->call('log', 'yes');

    expect(SeasonMember::query()->sole()->user_id)->toBeNull();
});

it('links an attached booklet through the loan the season keeps for it', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $booklet = Booklet::factory()->create(['user_id' => $season->user_id, 'title' => 'Karácsonyi füzet']);

    $attachment = app(SeasonSharingService::class)->attach($event, $booklet);

    get($loan->url())
        ->assertOk()
        ->assertSee('Karácsonyi füzet')
        ->assertSee($attachment->loan->url(), false);
});

it('opens one occasion of the season on its own page', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    SeasonEvent::factory()->create(['season_id' => $season->id, 'name' => 'Húsvéti vigília']);

    get(route('season.loan.event', ['token' => $loan->token, 'event' => $event->id]))
        ->assertOk()
        ->assertSee('Éjféli mise')
        ->assertDontSee('Húsvéti vigília')
        ->assertSee(route('season.loan', ['token' => $loan->token]), false);
});

it('answers 404 for an occasion of another season or behind a recalled link', function () {
    [, $loan, $event] = sharedSeasonWithEvent();
    $otherEvent = SeasonEvent::factory()->create();

    get(route('season.loan.event', ['token' => $loan->token, 'event' => $otherEvent->id]))->assertNotFound();

    $loan->revoke();

    get(route('season.loan.event', ['token' => $loan->token, 'event' => $event->id]))->assertNotFound();
});

it('links each date of the season to its own page', function () {
    [, $loan, $event] = sharedSeasonWithEvent();

    get($loan->url())
        ->assertSee(route('season.loan.event', ['token' => $loan->token, 'event' => $event->id]), false);
});

it('takes answers on an occasion page', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    $member = SeasonMember::factory()->create(['season_id' => $season->id]);

    Livewire::test(SeasonLoanView::class, ['token' => $loan->token, 'event' => $event->id])
        ->assertSet('loggingEventId', $event->id)
        ->set('logName', $member->name)
        ->call('log', AttendanceStatus::Yes->value);

    expect(SeasonAttendance::query()->where('season_event_id', $event->id)->value('status'))
        ->toBe(AttendanceStatus::Yes);
});

it('puts the booklets first on an occasion page, then the other materials, then the names', function () {
    [$season, $loan, $event] = sharedSeasonWithEvent();
    SeasonEventAttachment::factory()->create([
        'season_event_id' => $event->id,
        'url' => 'https://drive.example.com/felvetel',
        'label' => 'Próbafelvétel',
        'position' => 1,
    ]);
    $booklet = Booklet::factory()->create(['user_id' => $season->user_id, 'title' => 'Karácsonyi füzet']);
    $attachment = app(SeasonSharingService::class)->attach($event, $booklet);

    get(route('season.loan.event', ['token' => $loan->token, 'event' => $event->id]))
        ->assertOk()
        ->assertSeeInOrder([
            $attachment->loan->url(),
            'Karácsonyi füzet',
            'https://drive.example.com/felvetel',
            'Próbafelvétel',
            'drive.example.com',
            __('Who is coming?'),
        ], false);
});
