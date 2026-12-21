<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExportBookletLoanPdfRequest;
use App\Services\BookletPdfResponder;
use Illuminate\Http\Response;

/**
 * The shared booklet as a PDF, for whoever holds its link.
 *
 * BookletPdfExportController's twin, differing only in who is asking.
 */
class BookletLoanPdfExportController extends Controller
{
    public function __invoke(ExportBookletLoanPdfRequest $request, BookletPdfResponder $responder): Response
    {
        return $responder->respond(
            $request->booklet(),
            $request->validated('pages'),
            $request->imposition(),
            $request->user(),
            $request->loan(),
        );
    }
}
