<?php

namespace App\Http\Requests;

use App\Models\Booklet;
use App\Models\Loan;
use App\Services\LoanAccessService;

/**
 * The same pages under the same limits, let in by the booklet's link rather than
 * by its policy.
 */
class ExportBookletLoanPdfRequest extends ExportBookletPdfRequest
{
    private ?Loan $loan = null;

    public function authorize(): bool
    {
        $this->loan();

        return true;
    }

    /**
     * The live loan behind the token. A token that is unknown, recalled or not a
     * booklet's is a page that does not exist, as it is on the reader itself.
     */
    public function loan(): Loan
    {
        $this->loan ??= app(LoanAccessService::class)->resolveOfType($this->route('token'), Booklet::class);

        abort_if(! $this->loan instanceof Loan, 404);

        return $this->loan;
    }

    public function booklet(): Booklet
    {
        /** @var Booklet $booklet */
        $booklet = $this->loan()->lendable;

        return $booklet;
    }
}
