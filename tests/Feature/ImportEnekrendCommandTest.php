<?php

use App\Models\Collection;
use App\Models\Music;
use App\Models\MusicPlan;
use App\Models\MusicPlanSlot;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;

use function Pest\Laravel\artisan;

beforeEach(function () {
    Http::fake(['*' => Http::response(['celebration' => [
        ['name' => 'évközi 2. vasárnap', 'dateISO' => '2027-01-17', 'celebrationKey' => 0],
    ]])]);

    $this->user = User::factory()->create();
    $this->song = Music::factory()->create(['title' => 'Fényességes', 'is_private' => false]);
    $book = Collection::factory()->create(['abbreviation' => 'TESZT']);
    $this->song->collections()->attach($book, ['order_number' => '191']);

    foreach (['Teszt bevonulás' => 20, 'Teszt kyrie' => 30, 'Teszt felajánlás' => 70] as $name => $priority) {
        MusicPlanSlot::create(['name' => $name, 'priority' => $priority]);
    }
});

function importEnekrend(User $user, array $overrides = [], array $options = []): PendingCommand
{
    $path = tempnam(sys_get_temp_dir(), 'enekrend');
    file_put_contents($path, json_encode([[
        'id' => '2027-039',
        'date' => '2027-01-17',
        'celebration' => 'évközi 2. vasárnap',
        'custom_celebration' => null,
        'variant' => null,
        'source' => 'Jan. 17. ÉVK. II. VASÁRNAP',
        'unresolved' => [],
        'slots' => ['Teszt bevonulás' => [
            ['ref' => 'TESZT 191', 'title' => 'Fényességes', 'flag' => 'low_priority', 'verses' => [1, 3]],
        ]],
        ...$overrides,
    ]]));

    return artisan('cantores:import-enekrend', ['file' => $path, '--user' => $user->id, ...$options]);
}

it('creates a private plan with flags and verses', function () {
    importEnekrend($this->user)->assertSuccessful();

    $plan = MusicPlan::whereBelongsTo($this->user)->sole();
    $assignment = $plan->musicAssignments()->sole();

    expect($plan->is_private)->toBeTrue()
        ->and($plan->celebration->name)->toBe('évközi 2. vasárnap')
        ->and($assignment->music_id)->toBe($this->song->id)
        ->and($assignment->flag->name)->toBe('low_priority')
        ->and($assignment->scopes->pluck('scope_number')->all())->toBe([1, 3]);
});

it('does not import the same entry twice', function () {
    importEnekrend($this->user)->assertSuccessful();
    importEnekrend($this->user)->assertSuccessful();

    expect(MusicPlan::whereBelongsTo($this->user)->count())->toBe(1);
});

it('leaves a celebration alone when the user already planned it by hand', function () {
    importEnekrend($this->user)->assertSuccessful();
    MusicPlan::whereBelongsTo($this->user)->sole()->update(['private_notes' => null]);

    importEnekrend($this->user)->assertSuccessful();

    expect(MusicPlan::whereBelongsTo($this->user)->count())->toBe(1);
});

it('leaves out and reports a song whose title does not match its number', function () {
    importEnekrend($this->user, ['slots' => ['Teszt bevonulás' => [
        ['ref' => 'TESZT 191', 'title' => 'Másik ének', 'flag' => null, 'verses' => []],
    ]]])->expectsOutputToContain('TESZT 191 "Másik ének" matches 0 songs')->assertSuccessful();

    $plan = MusicPlan::whereBelongsTo($this->user)->sole();

    expect($plan->musicAssignments()->count())->toBe(0)
        ->and($plan->private_notes)->toContain('Másik ének');
});

it('orders slots by priority and keeps a custom slot behind its neighbour', function () {
    importEnekrend($this->user, ['slots' => [
        'Teszt bevonulás' => [], 'Teszt felajánlás' => [], 'Balázs-áldás' => [], 'Teszt kyrie' => [],
    ]])->assertSuccessful();

    $plan = MusicPlan::whereBelongsTo($this->user)->sole();

    expect($plan->slots()->orderByPivot('sequence')->pluck('name')->all())
        ->toBe(['Teszt bevonulás', 'Teszt kyrie', 'Teszt felajánlás', 'Balázs-áldás'])
        ->and($plan->customSlots()->pluck('name')->all())->toBe(['Balázs-áldás']);
});

it('creates a custom celebration when the calendar has none', function () {
    importEnekrend($this->user, ['celebration' => null, 'custom_celebration' => 'A teremtésvédelem világnapja'])
        ->assertSuccessful();

    expect(MusicPlan::whereBelongsTo($this->user)->sole()->celebration)
        ->name->toBe('A teremtésvédelem világnapja')
        ->is_custom->toBeTrue();
});

it('saves nothing for a dry run, an unknown celebration or a day outside the range', function (array $overrides, array $options) {
    importEnekrend($this->user, $overrides, $options)->assertSuccessful();

    expect(MusicPlan::whereBelongsTo($this->user)->count())->toBe(0);
})->with([
    'dry run' => [[], ['--dry-run' => true]],
    'unknown celebration' => [['celebration' => 'nincs ilyen'], []],
    'before the range' => [[], ['--from' => '2027-01-18']],
    'after the range' => [[], ['--to' => '2027-01-16']],
]);
