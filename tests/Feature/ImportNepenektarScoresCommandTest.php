<?php

use App\Enums\ScoreFormat;
use App\Models\Music;
use App\Models\MusicUrl;
use App\Models\Score;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;

use function Pest\Laravel\artisan;

function linkedSong(string $title = 'Ébredj, ember'): Music
{
    $music = Music::factory()->create(['title' => $title]);
    MusicUrl::create([
        'music_id' => $music->id,
        'url' => 'https://nepenektar.hu/idoszak/advent/liturgia/7/cantio/20/ebredj-ember',
        'label' => 'sheet_music',
        'user_id' => $music->user_id,
    ]);

    return $music;
}

function importNepenektarScores(User $user, array $overrides = [], array $options = []): PendingCommand
{
    $directory = sys_get_temp_dir().'/nepenektar-'.uniqid();
    File::ensureDirectoryExists($directory.'/incipits');
    File::put($directory.'/incipits/20-abc.png', 'png bytes');
    File::put($directory.'/scores.json', json_encode([[
        'id' => 20,
        'title' => 'Ébredj, ember',
        'links' => ['advent/liturgia/7/cantio/20/ebredj-ember'],
        'scores' => [
            ['format' => 'abc', 'content' => "L:1/4\nK:Bb\nD G ^F G |\nw: Éb-redj, em-ber, mély ál-mod-ból", 'variation' => null, 'public_preview' => true, 'incipit' => '20-abc.png'],
            ['format' => 'chordpro', 'content' => "Ébredj, ember,\nmély álmodból", 'variation' => 'Szöveg', 'public_preview' => false, 'incipit' => null],
        ],
        ...$overrides,
    ]]));

    return artisan('cantores:import-nepenektar-scores', ['file' => $directory.'/scores.json', '--user' => $user->id, ...$options]);
}

it('adds the tune with a public incipit and the full text as a private variation', function () {
    Storage::fake();
    $user = User::factory()->create();
    $music = linkedSong();

    importNepenektarScores($user)->assertSuccessful();

    [$tune, $text] = Score::whereBelongsTo($user)->orderBy('id')->get()->all();

    expect($tune->music_id)->toBe($music->id)
        ->and($tune->format)->toBe(ScoreFormat::Abc)
        ->and($tune->public_preview)->toBeTrue()
        ->and($tune->isPublished())->toBeFalse()
        ->and(Storage::get($tune->incipit_path))->toBe('png bytes')
        ->and($tune->urls->sole()->url)->toBe('https://nepenektar.hu/idoszak/advent/liturgia/7/cantio/20/ebredj-ember')
        ->and($text->format)->toBe(ScoreFormat::ChordPro)
        ->and($text->variation_name)->toBe('Szöveg')
        ->and($text->public_preview)->toBeFalse();
});

it('does not import the same entry twice, even after the score was edited', function () {
    Storage::fake();
    $user = User::factory()->create();
    linkedSong();

    importNepenektarScores($user)->assertSuccessful();
    Score::whereBelongsTo($user)->update(['content' => 'w: egé-szen más']);
    importNepenektarScores($user)->assertSuccessful();

    expect(Score::whereBelongsTo($user)->count())->toBe(2);
});

it('leaves a tune the user already has alone and only adds the text', function (string $format, string $content) {
    Storage::fake();
    $user = User::factory()->create();
    $score = Score::factory()->for($user)->for(linkedSong())->create(['format' => $format, 'content' => $content]);

    importNepenektarScores($user)->assertSuccessful();

    expect(Score::whereBelongsTo($user)->whereKeyNot($score)->sole()->format)->toBe(ScoreFormat::ChordPro)
        ->and($score->fresh()->content)->toBe($content);
})->with([
    'the first line only, in ABC' => ['abc', "K:Bb\nD G ^F G\nw: Éb-redj em-ber mély ál-mod-ból"],
    'the same words in Aretino' => ['aretino', "(g2) d g f g\nw: 1.~Éb-redj, em-ber, mély ál-mod-ból"],
    'the same words in GABC' => ['gabc', '(c4) Éb(f)redj,(g) em(h)ber,(h) mély(g) ál(f)mod(g)ból(h) (::)'],
]);

it('does not add the text again when the user has it with chords', function () {
    Storage::fake();
    $user = User::factory()->create();
    $text = Score::factory()->for($user)->for(linkedSong())->create(['format' => 'chordpro', 'content' => "%section 1\n[Gm]Ébredj, [D]ember,\nmély álmodból"]);

    importNepenektarScores($user)->assertSuccessful();

    expect(Score::whereBelongsTo($user)->whereKeyNot($text)->sole()->format)->toBe(ScoreFormat::Abc);
});

it('adds another tune of the same song under its own name', function () {
    Storage::fake();
    $user = User::factory()->create();
    Score::factory()->for($user)->for(linkedSong())->create(['format' => 'abc', 'content' => "K:C\nC D\nw: Hoz-zád e-me-lem lel-ke-met"]);

    importNepenektarScores($user)->assertSuccessful();

    expect(Score::whereBelongsTo($user)->pluck('variation_name')->all())
        ->toEqualCanonicalizing([null, 'Ébredj, ember (Népénektár)', 'Szöveg']);
});

it('keeps two pages of the same words as two tunes with one text', function () {
    Storage::fake();
    $user = User::factory()->create();
    $music = linkedSong();
    MusicUrl::create([
        'music_id' => $music->id,
        'url' => 'https://nepenektar.hu/idoszak/advent/liturgia/7/cantio/21/ebredj-ember-ii',
        'label' => 'sheet_music',
        'user_id' => $music->user_id,
    ]);

    importNepenektarScores($user)->assertSuccessful();
    importNepenektarScores($user, ['id' => 21, 'title' => 'Ébredj, ember (II.)', 'links' => ['advent/liturgia/7/cantio/21/ebredj-ember-ii']])->assertSuccessful();

    expect(Score::whereBelongsTo($user)->pluck('variation_name')->all())
        ->toEqualCanonicalizing([null, 'Szöveg', 'Ébredj, ember (II.) (Népénektár)']);
});

it('puts a page linked from several songs on the one with the same title', function () {
    Storage::fake();
    $user = User::factory()->create();
    linkedSong('Offertórium');
    $music = linkedSong();

    importNepenektarScores($user)->assertSuccessful();

    expect(Score::whereBelongsTo($user)->distinct()->pluck('music_id')->all())->toBe([$music->id]);
});

it('finds a song linked to the page outside the seasons', function () {
    Storage::fake();
    $user = User::factory()->create();
    $music = linkedSong();
    MusicUrl::whereBelongsTo($music)->sole()->update(['url' => 'https://nepenektar.hu/enek/20/ebredj-ember']);

    importNepenektarScores($user)->assertSuccessful();

    expect(Score::whereBelongsTo($music)->count())->toBe(2);
});

it('saves nothing for an unknown song or on a dry run', function (array $overrides, array $options, string $output) {
    Storage::fake();
    $user = User::factory()->create();
    linkedSong();

    importNepenektarScores($user, $overrides, $options)->expectsOutputToContain($output)->assertSuccessful();

    expect(Score::count())->toBe(0);
})->with([
    'unknown song' => [['links' => ['advent/liturgia/1/cantio/999/ismeretlen']], [], 'song not found: 1'],
    'dry run' => [[], ['--dry-run' => true], 'Would import: 2 scores'],
]);

it('writes the whole tune into a score that holds only a part of it', function (array $whole, string $part, string $completed) {
    Storage::fake();
    $user = User::factory()->create();
    $score = Score::factory()->for($user)->for(linkedSong())->create(['title' => 'Saját', 'format' => $whole['format'], 'content' => $part]);
    $tune = ['variation' => null, 'public_preview' => true, 'incipit' => '20-abc.png', ...$whole];

    importNepenektarScores($user, ['scores' => [$tune]], ['--complete' => true])->assertSuccessful();

    expect(Score::whereBelongsTo($user)->sole())
        ->id->toBe($score->id)
        ->title->toBe('Saját')
        ->content->toBe($completed)
        ->and(Storage::get($score->incipit_path))->toBe('png bytes')
        ->and(Storage::get(Storage::files('completed-scores')[0]))->json()->toBe([['id' => $score->id, 'format' => $whole['format'], 'content' => $part]]);
})->with([
    'the first line' => [
        ['format' => 'abc', 'content' => "K:F\nDAGA cdcB |\nw: a b c d e f g h\nFAGF ECDD |]\nw: a b c d e f g h"],
        "K:Dm\nD A G A | C'/D'/C'/B/ |",
        "K:F\nDAGA cdcB |\nw: a b c d e f g h\nFAGF ECDD |]\nw: a b c d e f g h",
    ],
    'a repeat written out' => [
        ['format' => 'abc', 'content' => "K:G\nEDEF GEBA :|\nGABB cBAG |\nBAGE EGFE |]"],
        "K:G\nEDEF GEBA | EDEF GEBA |",
        "K:G\nEDEF GEBA :|\nGABB cBAG |\nBAGE EGFE |]",
    ],
    'a chant with its own options' => [
        ['format' => 'aretino', 'content' => "(g2) (Kb) f g a (bb)b , a g f f |\nw: a b c d e f g h\nn: d e f g a g f f ||\nw: a b c d e f g h"],
        "%option: lyricDistance=0.5\n(g2) (Kb) f g a b , a g f f |\nw: a b c d e f g h",
        "%option: lyricDistance=0.5\n(g2) (Kb) f g a (bb)b , a g f f |\nw: a b c d e f g h\nn: d e f g a g f f ||\nw: a b c d e f g h",
    ],
]);

it('leaves a score as it is unless it is asked to complete a part of the same tune', function (string $content, array $options) {
    Storage::fake();
    $user = User::factory()->create();
    $score = Score::factory()->for($user)->for(linkedSong())->create(['format' => 'abc', 'content' => $content]);
    $tune = ['format' => 'abc', 'content' => "K:F\nDAGA cdcB |\nw: a\nFAGF ECDD |]\nw: b", 'variation' => null, 'public_preview' => true, 'incipit' => null];

    importNepenektarScores($user, ['scores' => [$tune]], $options)->assertSuccessful();

    expect($score->fresh()->content)->toBe($content)
        ->and(Storage::files('completed-scores'))->toBe([]);
})->with([
    'not asked' => ["K:F\nDAGA cdcB |\nw: a", []],
    'dry run' => ["K:F\nDAGA cdcB |\nw: a", ['--complete' => true, '--dry-run' => true]],
    'another tune' => ["K:F\nGGAG FEDC |\nw: a", ['--complete' => true]],
    'too short to tell' => ["K:F\nDAG |\nw: a", ['--complete' => true]],
    'all the words, without the psalm tone after them' => ["K:F\nDAGA cdcB |\nw: a b", ['--complete' => true]],
    'whole without its last note' => ["K:F\nDAGA cdcB | FAGF ECD |]\nw: a", ['--complete' => true]],
]);
