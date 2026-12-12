<?php

namespace App\Http\Controllers;

use App\Models\Projection;
use App\Models\ProjectionSlide;
use App\Services\QuoteImageStore;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the picture one quote in a deck is set on.
 */
class ProjectionQuoteImageController extends Controller
{
    use AuthorizesRequests;

    public function __invoke(QuoteImageStore $images, Projection $projection, ProjectionSlide $slide): Response
    {
        $this->authorize('update', $projection);

        abort_unless($slide->projection_id === $projection->id, 404);

        return $images->respond($slide->quote_image);
    }
}
