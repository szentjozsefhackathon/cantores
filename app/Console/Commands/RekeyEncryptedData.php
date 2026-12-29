<?php

namespace App\Console\Commands;

use App\Services\ScoreFileCipher;
use App\Services\ScoreFileStorage;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Moves everything encrypted at rest onto the current APP_KEY.
 *
 * Run it with the new key in APP_KEY and the old one in APP_PREVIOUS_KEYS. Once
 * `--check` succeeds, nothing stored needs the old key and it can be removed,
 * which it must be if it has leaked: Laravel goes on accepting cookies made
 * with any key it still holds.
 *
 * Rows are written through the query builder, because the plaintext has not
 * changed: saving a ScoreUrl would send published scores back to review.
 */
class RekeyEncryptedData extends Command
{
    /** Every column holding a Laravel envelope. A new encrypted cast belongs here too. */
    private const COLUMNS = [
        'score_urls' => ['url'],
        'users' => ['two_factor_secret', 'two_factor_recovery_codes'],
    ];

    /** Outside `score-files/` so a stray temporary is never mistaken for an artifact. */
    private const STAGING = 'rekeying';

    protected $signature = 'encryption:rekey
                            {--check : Change nothing, and fail if anything still needs re-encrypting}';

    protected $description = 'Re-encrypt stored data with the current application key';

    private int $pending = 0;

    private int $failed = 0;

    public function handle(ScoreFileStorage $storage, ScoreFileCipher $cipher): int
    {
        $this->pending = 0;
        $this->failed = 0;

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->rekeyColumn($table, $column);
            }
        }

        $this->rekeyScoreFiles($storage, $cipher);

        if ($this->option('check')) {
            $this->info("{$this->pending} value(s) still need re-encrypting.");

            return $this->pending === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf('Re-encrypted %d value(s), %d failed.', $this->pending - $this->failed, $this->failed));

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function rekeyColumn(string $table, string $column): void
    {
        $current = $this->currentKeyOnly();

        DB::table($table)->select(['id', $column])->whereNotNull($column)->lazyById()->each(
            function (object $row) use ($table, $column, $current): void {
                $stored = $row->{$column};

                try {
                    $current->decryptString($stored);

                    return;
                } catch (DecryptException) {
                    $this->pending++;
                }

                if ($this->option('check')) {
                    return;
                }

                try {
                    $updated = DB::table($table)
                        ->where('id', $row->id)
                        ->where($column, $stored)
                        ->update([$column => Crypt::encryptString(Crypt::decryptString($stored))]);

                    if ($updated !== 1) {
                        throw new RuntimeException('changed while it was being re-encrypted; run again');
                    }
                } catch (\Throwable $e) {
                    $this->reportFailure("{$table}.{$column} #{$row->id}", $e);
                }
            }
        );
    }

    private function rekeyScoreFiles(ScoreFileStorage $storage, ScoreFileCipher $cipher): void
    {
        $disk = $storage->disk();

        foreach ($disk->allFiles('score-files') as $path) {
            if ($cipher->isSealedWithCurrentKey((string) $disk->get($path))) {
                continue;
            }

            $this->pending++;

            if ($this->option('check')) {
                continue;
            }

            try {
                $staged = self::STAGING.'/'.sha1($path);

                if (! $disk->put($staged, $cipher->encrypt($storage->get($path))) || ! $disk->move($staged, $path)) {
                    throw new RuntimeException('could not be written');
                }
            } catch (\Throwable $e) {
                $this->reportFailure($path, $e);
            }
        }

        if (! $this->option('check')) {
            $disk->deleteDirectory(self::STAGING);
        }
    }

    /** The application's encrypter without its previous keys, to tell which key a value needs. */
    private function currentKeyOnly(): Encrypter
    {
        return new Encrypter(Crypt::getKey(), config('app.cipher'));
    }

    private function reportFailure(string $what, \Throwable $e): void
    {
        $this->failed++;
        $this->error("{$what}: {$e->getMessage()}");
    }
}
