<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExportBookletPdfRequest;
use App\Models\Booklet;
use App\Services\BookletPdfResponder;
use Illuminate\Http\Response;

class BookletPdfExportController extends Controller
{
    public function __invoke(ExportBookletPdfRequest $request, Booklet $booklet, BookletPdfResponder $responder): Response
    {
        return $responder->respond($booklet, $request->validated('pages'), $request->imposition(), $request->user());
    }
}
