<?php

use App\Models\Score;
use App\Models\ScoreFile;
use App\Models\ScoreUrl;
use App\Models\User;
use App\Services\ScoreFileStorage;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rotating APP_KEY. What matters is that everything still opens once the old
 * key is gone, and that `--check` never says so when it is not true.
 */
beforeEach(function () {
    Storage::fake('private');

    $this->oldKey = random_bytes(32);
    $this->newKey = random_bytes(32);
    holdKeys($this->oldKey);
});

function holdKeys(string $current, string ...$previous): void
{
    Crypt::swap((new Encrypter($current, config('app.cipher')))->previousKeys($previous));
}

it('leaves everything readable with the new key alone', function () {
    $scoreUrl = ScoreUrl::create(['score_id' => Score::factory()->create()->id, 'url' => 'https://example.com/score']);
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update([
        'two_factor_secret' => Crypt::encrypt('SECRET'),
        'two_factor_recovery_codes' => Crypt::encrypt('["code"]'),
    ]);
    $scoreFile = ScoreFile::factory()->create();
    app(ScoreFileStorage::class)->put($scoreFile->pagePath(1), 'compact');
    Storage::disk('private')->put($scoreFile->pagePath(2), Crypt::encryptString('legacy'));

    holdKeys($this->newKey, $this->oldKey);
    $this->artisan('encryption:rekey --check')->expectsOutputToContain('5 value(s)')->assertFailed();
    $this->artisan('encryption:rekey')->assertSuccessful();

    holdKeys($this->newKey);
    $this->artisan('encryption:rekey --check')->assertSuccessful();

    $row = DB::table('users')->find($user->id);
    expect($scoreUrl->fresh()->url)->toBe('https://example.com/score')
        ->and(Crypt::decrypt($row->two_factor_secret))->toBe('SECRET')
        ->and(Crypt::decrypt($row->two_factor_recovery_codes))->toBe('["code"]')
        ->and(app(ScoreFileStorage::class)->get($scoreFile->pagePath(1)))->toBe('compact')
        ->and(app(ScoreFileStorage::class)->get($scoreFile->pagePath(2)))->toBe('legacy');
});

it('changes nothing when only checking', function () {
    $scoreFile = ScoreFile::factory()->create();
    app(ScoreFileStorage::class)->put($scoreFile->pagePath(1), 'a page');
    $before = Storage::disk('private')->get($scoreFile->pagePath(1));

    holdKeys($this->newKey, $this->oldKey);
    $this->artisan('encryption:rekey --check')->assertFailed();

    expect(Storage::disk('private')->get($scoreFile->pagePath(1)))->toBe($before);
});

it('reports what no key opens and leaves it alone', function () {
    $scoreUrl = ScoreUrl::create(['score_id' => Score::factory()->create()->id, 'url' => 'https://example.com/score']);
    $scoreFile = ScoreFile::factory()->create();
    app(ScoreFileStorage::class)->put($scoreFile->pagePath(1), 'a page');
    $row = DB::table('score_urls')->find($scoreUrl->id)->url;
    $file = Storage::disk('private')->get($scoreFile->pagePath(1));

    holdKeys($this->newKey);
    $this->artisan('encryption:rekey')->expectsOutputToContain('2 failed')->assertFailed();

    expect(DB::table('score_urls')->find($scoreUrl->id)->url)->toBe($row)
        ->and(Storage::disk('private')->get($scoreFile->pagePath(1)))->toBe($file);
});
