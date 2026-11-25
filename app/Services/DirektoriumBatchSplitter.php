<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * Splits a marker-pdf Direktórium markdown into overlapping page batches, builds the
 * day-splitting prompt for each batch, and turns a model's answer back into entries.
 *
 * The model itself runs outside the application (Claude Code on the developer's
 * machine, see direktorium-claude.sh); this class only prepares and reads files.
 */
class DirektoriumBatchSplitter
{
    /**
     * Number of extra pages in one batch after its first page.
     * Smaller batches = more accurate, larger = fewer model calls.
     */
    public const PAGES_PER_BATCH = 4;

    /**
     * Split a marker-pdf paginated markdown into a page-number-indexed array.
     * marker-pdf --paginate_output separates pages with: {PAGE_NUMBER}---…--- (48 dashes).
     *
     * @return array<int, string>
     */
    public function pages(string $markdown): array
    {
        $parts = preg_split('/\n*\{(\d+)\}-+\n*/u', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE);

        $pages = [];

        for ($i = 1; $i < count($parts); $i += 2) {
            $pages[(int) $parts[$i]] = trim($parts[$i + 1] ?? '');
        }

        return $pages;
    }

    /**
     * Overlapping sliding window: each batch shares its last page with the next batch's first page,
     * so day entries that span a page boundary are fully visible in at least one batch.
     *
     * @param  array<int, string>  $pages
     * @return list<array{first: int, last: int}>
     */
    public function batches(array $pages, int $startPage, ?int $endPage): array
    {
        $totalPages = $pages ? max(array_keys($pages)) : 0;
        $rangeStart = max(1, $startPage);
        $rangeEnd = min($totalPages, $endPage ?? $totalPages);

        $batches = [];

        for ($first = $rangeStart; $first <= $rangeEnd;) {
            $last = min($first + self::PAGES_PER_BATCH, $rangeEnd);
            $batches[] = ['first' => $first, 'last' => $last];

            if ($last >= $rangeEnd) {
                break;
            }

            $first = $last;
        }

        return $batches;
    }

    /**
     * @param  array<int, string>  $pages
     * @return array<int, string>
     */
    public function batchPages(array $pages, int $firstPage, int $lastPage): array
    {
        return array_filter(
            $pages,
            fn (int $page): bool => $page >= $firstPage && $page <= $lastPage,
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function batchName(int $firstPage, int $lastPage): string
    {
        return sprintf('batch-%03d-%03d', $firstPage, $lastPage);
    }

    /**
     * Page markers are left out of the text: they confuse the model into treating page breaks
     * as day boundaries. Page numbers are resolved afterwards in resolvePageNumbers().
     *
     * @param  array<int, string>  $batchPages
     * @param  bool  $endsDocument  Whether the batch holds the last page, so its last day is complete
     */
    public function prompt(int $year, array $batchPages, int $firstPage, bool $endsDocument = false): string
    {
        $batchText = trim(implode("\n\n", $batchPages));
        $prevYear = $year - 1;

        $yearHint = $firstPage >= 50
            ? "All dates in this text are in {$year}."
            : "November and December dates = {$prevYear}. All other months = {$year}.";

        $trailingRule = $endsDocument
            ? '- This text is the END of the document, so its last day is complete: include it as well.'
            : '- If the text ends mid-day (the last day has no following day header), skip that trailing fragment'
                ."\n  too — it will be fully captured in the next batch.";

        return <<<PROMPT
        You are parsing a Hungarian Catholic Direktorium ({$year} edition).
        {$yearHint}

        TASK: Split the text into one entry per calendar day. Return each day's FULL ORIGINAL TEXT unchanged.

        A new day starts ONLY with a day header: a number followed by a day-of-week abbreviation on the next line
        (e.g. "30.\\nVAS", "1.\\nHÉ", "8.\\nHÉ"). The month name appears at the top or inline between days.
        Every line belongs to the most recent day header above it. Nothing else starts a new day.

        Only include days that are COMPLETE in this text:
        - If the text begins with content that belongs to a day whose header is NOT visible in this text,
          skip that leading fragment entirely — it was fully captured in the previous batch.
        {$trailingRule}
        Only return days whose day header AND full content are both present in this text.

        Return a JSON array:
        [{"entry_date": "YYYY-MM-DD", "markdown_text": "full original text of this day"}]

        Return ONLY the JSON array, without any commentary. No calendar days found → return [].

        TEXT:
        {$batchText}
        PROMPT;
    }

    /**
     * Turn a model answer into entries, keyed by date (the last entry of a date wins).
     *
     * @param  array<int, string>  $batchPages
     * @return array<string, array{entry_date: string, markdown_text: string, pdf_page_start: int|null, pdf_page_end: int|null}>
     */
    public function entriesFromResponse(string $response, array $batchPages): array
    {
        $json = $this->extractJson($response);
        $decoded = $json === null ? null : json_decode($json, true);

        if (! is_array($decoded)) {
            return [];
        }

        $entries = [];

        foreach ($decoded as $entryData) {
            if (! is_array($entryData) || empty($entryData['entry_date']) || empty($entryData['markdown_text'])) {
                continue;
            }

            try {
                $date = Carbon::parse($entryData['entry_date'])->format('Y-m-d');
            } catch (\Exception) {
                continue;
            }

            [$pageStart, $pageEnd] = $this->resolvePageNumbers($entryData['markdown_text'], $batchPages);

            $entries[$date] = [
                'entry_date' => $date,
                'markdown_text' => $entryData['markdown_text'],
                'pdf_page_start' => $pageStart,
                'pdf_page_end' => $pageEnd,
            ];
        }

        return $entries;
    }

    public function isValidResponse(string $response): bool
    {
        $json = $this->extractJson($response);

        return $json !== null && is_array(json_decode($json, true));
    }

    /**
     * Find which PDF pages an entry's text spans by matching a snippet against the original page contents.
     *
     * @param  array<int, string>  $batchPages
     * @return array{int|null, int|null}
     */
    private function resolvePageNumbers(string $markdownText, array $batchPages): array
    {
        $snippet = mb_substr(trim($markdownText), 0, 60);

        if ($snippet === '') {
            return [null, null];
        }

        $startPage = null;
        $endPage = null;

        foreach ($batchPages as $pageNum => $pageContent) {
            if (mb_stripos($pageContent, $snippet) !== false) {
                $startPage = $pageNum;
                break;
            }
        }

        if ($startPage !== null) {
            $endSnippet = mb_substr(trim($markdownText), -60);
            foreach (array_reverse($batchPages, true) as $pageNum => $pageContent) {
                if ($pageNum > $startPage && mb_stripos($pageContent, $endSnippet) !== false) {
                    $endPage = $pageNum;
                    break;
                }
            }
        }

        return [$startPage, $endPage];
    }

    private function extractJson(string $text): ?string
    {
        if (preg_match('/```json\s*([\s\S]*?)\s*```/i', $text, $matches)) {
            return $matches[1];
        }

        if (preg_match('/(\[[\s\S]*\])/s', $text, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
