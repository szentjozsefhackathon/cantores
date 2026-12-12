<?php

namespace App\Services;

use App\Models\BookletScore;
use App\Models\ProjectionSlide;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the pictures quotes are set on.
 *
 * Named by their contents and shared between rows: a duplicated deck points at
 * the same file, so nothing is deleted when one row lets go of it. Files no row
 * points at are swept up by cantores:prune-quote-images.
 */
class QuoteImageStore
{
    private const DISK = 'private';

    private const ROOT = 'quote-images';

    private const QUALITY = 88;

    /** How long an unused file is left alone, so an upload is never swept mid-save. */
    private const GRACE_SECONDS = 86400;

    /**
     * Re-encoded rather than kept as it came: what is served is then certainly
     * a picture, and a phone's photo no longer says where it was taken.
     */
    public function store(UploadedFile $file, User $owner): string
    {
        $source = @imagecreatefromstring((string) $file->get());

        if ($source === false) {
            throw new RuntimeException('The uploaded picture cannot be read.');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);

        ob_start();
        imagejpeg($canvas, null, self::QUALITY);
        $bytes = (string) ob_get_clean();

        $path = self::ROOT.'/'.$owner->getKey().'/'.sha1($bytes).'.jpg';

        if (! $this->disk()->put($path, $bytes)) {
            throw new RuntimeException('The uploaded picture could not be stored.');
        }

        return $path;
    }

    public function respond(?string $path): Response
    {
        abort_if($path === null || ! $this->disk()->exists($path), 404);

        // The URL names the contents, so it may be kept — by this browser only.
        return $this->disk()->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    /** What a URL carries so that another picture is another address. */
    public static function version(string $path): string
    {
        return substr(basename($path, '.jpg'), 0, 12);
    }

    public function deleteAllOf(User $owner): void
    {
        $this->disk()->deleteDirectory(self::ROOT.'/'.$owner->getKey());
    }

    /**
     * Files that no row of any booklet or deck points at.
     *
     * @return list<string>
     */
    public function unused(): array
    {
        $before = now()->getTimestamp() - self::GRACE_SECONDS;

        $files = array_filter(
            $this->disk()->allFiles(self::ROOT),
            fn (string $path): bool => $this->disk()->lastModified($path) < $before,
        );

        $used = [
            ...BookletScore::query()->whereNotNull('quote_image')->distinct()->pluck('quote_image')->all(),
            ...ProjectionSlide::query()->whereNotNull('quote_image')->distinct()->pluck('quote_image')->all(),
        ];

        return array_values(array_diff($files, $used));
    }

    /**
     * @param  list<string>  $paths
     */
    public function delete(array $paths): void
    {
        $this->disk()->delete($paths);
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk(self::DISK);
    }
}
