<?php

namespace App\Concerns;

use App\Enums\ScoreFormat;
use App\Models\User;
use App\Services\QuoteImageStore;
use App\Support\QuoteFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * A row of words that may be set as a picture, for the booklet's row and the
 * deck's alike.
 *
 * The component brings `$entry`, `$textFormat` and `announceChange()`; what
 * differs between the two documents is only which one is asked for permission.
 */
trait EditsQuoteImage
{
    use WithFileUploads;

    /**
     * How the quote is set — see App\Support\QuoteFields. Empty on a row that
     * is not one.
     *
     * @var array<string, mixed>
     */
    public array $quote = [];

    /**
     * The picture on its way up. The browser has already turned it upright and
     * brought it down to size: see resources/js/quote-picture.js.
     *
     * @var TemporaryUploadedFile|null
     */
    public $picture = null;

    /** The booklet or the projection this row is in. */
    abstract protected function quoteDocument(): Model;

    /** The picture this row holds, addressed for its owner. */
    abstract public function pictureUrl(): ?string;

    /** Take up again what the row says its words are written in. */
    private function readNotation(): void
    {
        $this->quote = $this->entry->isQuote() ? QuoteFields::sanitize($this->entry->quote) : [];
        $this->textFormat = $this->entry->isQuote() ? 'quote' : $this->entry->text_format?->value;
    }

    /**
     * Write these words in another notation, or set them as a picture.
     *
     * What was adjusted goes with the old one: the knobs of Markdown and of
     * each format are different knobs, and a size chosen for a paragraph means
     * nothing to a staff.
     */
    public function updatedTextFormat(): void
    {
        $this->authorize('update', $this->quoteDocument());
        $this->validate(['textFormat' => ['nullable', Rule::in(['quote', ...array_column(ScoreFormat::cases(), 'value')])]]);

        if (! $this->entry->isText()) {
            return;
        }

        $isQuote = $this->textFormat === 'quote';

        $this->entry->update([
            'text_format' => $isQuote ? null : ($this->textFormat ?: null),
            'settings_override' => null,
            'quote' => $isQuote ? QuoteFields::DEFAULTS : null,
            'quote_image' => null,
        ]);

        $this->readNotation();
        $this->announceChange();
    }

    public function updatedQuote(): void
    {
        $this->authorize('update', $this->quoteDocument());

        if (! $this->entry->isQuote()) {
            return;
        }

        $this->quote = QuoteFields::sanitize($this->quote);
        $this->entry->update(['quote' => $this->quote]);

        $this->announceChange();
    }

    public function updatedPicture(): void
    {
        $document = $this->quoteDocument();
        $this->authorize('update', $document);

        if (! $this->entry->isQuote()) {
            return;
        }

        try {
            $this->validate(['picture' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:max_width=2400,max_height=2400']]);

            /** @var User $owner */
            $owner = $document->user;

            $this->entry->update(['quote_image' => app(QuoteImageStore::class)->store($this->picture, $owner)]);
        } finally {
            $this->picture = null;
        }

        $this->announceChange();
    }

    public function removePicture(): void
    {
        $this->authorize('update', $this->quoteDocument());

        $this->entry->update(['quote_image' => null]);

        $this->announceChange();
    }
}
