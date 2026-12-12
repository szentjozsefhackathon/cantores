<?php

namespace App\Http\Controllers;

use App\Models\Booklet;
use App\Models\BookletScore;
use App\Models\Loan;
use App\Services\LoanAccessService;
use App\Services\QuoteImageStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a quote's picture to whoever holds the booklet's link, for as long as
 * the link lives.
 */
class BookletLoanQuoteImageController extends Controller
{
    public function __invoke(LoanAccessService $loans, QuoteImageStore $images, string $token, BookletScore $entry): Response
    {
        $loan = $loans->resolveOfType($token, Booklet::class);

        abort_if(! $loan instanceof Loan, 404);
        abort_unless($entry->booklet_id === $loan->lendable->getKey(), 404);

        return $images->respond($entry->quote_image);
    }
}
