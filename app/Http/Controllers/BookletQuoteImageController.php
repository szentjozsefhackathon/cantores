<?php

namespace App\Http\Controllers;

use App\Models\Booklet;
use App\Models\BookletScore;
use App\Services\QuoteImageStore;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the picture one quote in a booklet is set on.
 */
class BookletQuoteImageController extends Controller
{
    use AuthorizesRequests;

    public function __invoke(QuoteImageStore $images, Booklet $booklet, BookletScore $entry): Response
    {
        $this->authorize('update', $booklet);

        abort_unless($entry->booklet_id === $booklet->id, 404);

        return $images->respond($entry->quote_image);
    }
}
