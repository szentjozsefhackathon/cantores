<?php

namespace App\Livewire\Pages;

use App\Enums\AttendanceStatus;
use App\Models\Loan;
use App\Models\MusicPlan;
use App\Models\Season;
use App\Models\SeasonAttendance;
use App\Models\SeasonEvent;
use App\Models\SeasonMember;
use App\Services\LoanAccessService;
use App\Services\LoanKeepingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View as IlluminateView;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A season as the choir sees it, on the link the leader sent round.
 *
 * The one lending link that writes, and it works like a sheet of paper pinned to
 * the choir room's door rather than like a sign-up form: under each date is who
 * is coming, and anyone holding the link writes a name there — their own, or
 * their sister's because she said so at lunch — with a few words beside it if
 * need be. Nobody says who they are first. A choir is a room of people who know
 * each other, and an account per alto is the friction that would leave the list
 * empty; the list itself stays the leader's to tidy in the editor.
 *
 * The browser remembers the names written from it, in a cookie per season, and
 * offers each of them on every date, so the rest of the season is one tap apiece.
 *
 * Every action resolves the token again before it touches anything, so a
 * recalled link stops taking answers at the moment it stops showing the page.
 *
 * With an event in the URL it is that one occasion's landing page: the same
 * link, the same remembered names, only the one date — and a way back to the
 * whole season. There the music to sing from comes first, and the names after.
 */
class SeasonLoanView extends Component
{
    /** Answers one browser may give in a minute: a whole season clicked through, not a script. */
    private const ANSWERS_PER_MINUTE = 120;

    /** New names one visitor may add in an hour: friends too, and a whole choir may share the parish wifi. */
    private const NAMES_PER_HOUR = 40;

    /** How many names one browser keeps at hand on every date. */
    private const REMEMBERED_NAMES = 8;

    public string $loanToken = '';

    #[Locked]
    public int $seasonId;

    public string $seasonName = '';

    public string $ownerName = '';

    /**
     * The names this browser has written, in the order it first wrote them.
     *
     * @var list<int>
     */
    #[Locked]
    public array $memberIds = [];

    /** The date a name is being written under, or null while none is. */
    #[Locked]
    public ?int $loggingEventId = null;

    public string $logName = '';

    public string $logNote = '';

    public bool $showPast = false;

    /** The one occasion this page is about, or null for the whole season. */
    #[Locked]
    public ?int $eventId = null;

    public function mount(string $token, ?int $event = null): void
    {
        $loan = app(LoanAccessService::class)->resolveOfType($token, Season::class);

        abort_if(! $loan instanceof Loan, 404);

        $loan->touchLastViewed();

        app(LoanKeepingService::class)->recordOpen($loan, Auth::user());

        /** @var Season $season */
        $season = $loan->lendable;

        $this->loanToken = $token;
        $this->seasonId = $season->id;
        $this->seasonName = $season->name;
        $this->ownerName = $season->user?->displayName ?? '';
        $this->memberIds = $this->rememberedMemberIds($season);

        if ($event !== null) {
            abort_unless($season->events()->whereKey($event)->exists(), 404);

            $this->eventId = $event;

            // The list of names is folded up on a date's own page; whoever unfolds
            // it without a name at hand came to write one, so the form is ready.
            $this->loggingEventId = $this->memberIds === [] ? $event : null;
        }
    }

    /**
     * The season, through the link, on every request.
     */
    #[Computed]
    public function season(): Season
    {
        $loan = app(LoanAccessService::class)->resolveOfType($this->loanToken, Season::class);

        abort_if(! $loan instanceof Loan, 404);

        /** @var Season */
        return $loan->lendable;
    }

    /**
     * Whether the leader is looking at their own season through the link.
     */
    #[Computed]
    public function isOwner(): bool
    {
        return Auth::check() && $this->season->user_id === Auth::id();
    }

    /**
     * @return Collection<int, SeasonEvent>
     */
    #[Computed]
    public function events(): Collection
    {
        return $this->season->events()
            ->when($this->eventId !== null, fn (Builder $query) => $query->whereKey($this->eventId))
            ->when($this->eventId === null && ! $this->showPast, fn (Builder $query) => $query->whereDate('date', '>=', today()))
            ->with([
                'celebration',
                'attachments' => fn ($query) => $query->with('loan')->with(['lendable' => fn (MorphTo $morph) => $morph->morphWith([
                    MusicPlan::class => ['celebration'],
                ])]),
                'attendances.member',
            ])
            ->get();
    }

    #[Computed]
    public function pastCount(): int
    {
        if ($this->eventId !== null) {
            return 0;
        }

        return $this->season->events()->whereDate('date', '<', today())->count();
    }

    /**
     * @return Collection<int, SeasonMember>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->season->members()->get();
    }

    /**
     * The members this browser has written before, in that order.
     *
     * @return Collection<int, SeasonMember>
     */
    #[Computed]
    public function myMembers(): Collection
    {
        return $this->members
            ->whereIn('id', $this->memberIds)
            ->sortBy(fn (SeasonMember $member) => array_search($member->id, $this->memberIds, true))
            ->values();
    }

    /**
     * Open the little form under a date for writing a name there.
     */
    public function openLog(int $eventId): void
    {
        $this->loggingEventId = $this->findEvent($eventId)->id;

        $this->reset('logName', 'logNote');
        $this->resetValidation();
    }

    public function closeLog(): void
    {
        $this->reset('loggingEventId', 'logName', 'logNote');
        $this->resetValidation();
    }

    /**
     * Write a name under the open date. A name already on the season's list,
     * written another way round in case, is that member rather than a second one.
     */
    public function log(string $status): void
    {
        $answer = AttendanceStatus::tryFrom($status);

        if ($answer === null || $this->loggingEventId === null) {
            return;
        }

        $event = $this->findEvent($this->loggingEventId);

        $this->logName = Str::squish($this->logName);
        $this->logNote = Str::squish($this->logNote);

        $this->validate([
            'logName' => ['required', 'string', 'max:60'],
            'logNote' => ['nullable', 'string', 'max:140'],
        ], attributes: [
            'logName' => __('Name'),
            'logNote' => __('Note'),
        ]);

        if ($this->isAnsweringTooFast()) {
            return;
        }

        $member = $this->findOrAddMember($this->logName);

        if (! $member instanceof SeasonMember) {
            $this->addError('logName', __('Too many new names from this browser. Please try again later.'));

            return;
        }

        SeasonAttendance::query()->updateOrCreate(
            ['season_event_id' => $event->id, 'season_member_id' => $member->id],
            $this->logNote === '' ? ['status' => $answer] : ['status' => $answer, 'note' => $this->logNote],
        );

        $this->remember($member);
        $this->closeLog();

        unset($this->events);
    }

    /**
     * Give, change or — by pressing the same answer again — take back one
     * member's answer for one date.
     */
    public function respond(int $eventId, int $memberId, string $status): void
    {
        $answer = AttendanceStatus::tryFrom($status);

        if ($answer === null) {
            return;
        }

        $event = $this->findEvent($eventId);
        $member = $this->findMember($memberId);

        if ($this->isAnsweringTooFast()) {
            return;
        }

        $attendance = SeasonAttendance::query()
            ->where('season_event_id', $event->id)
            ->where('season_member_id', $member->id)
            ->first();

        if ($attendance?->status === $answer) {
            $attendance->delete();
        } else {
            SeasonAttendance::query()->updateOrCreate(
                ['season_event_id' => $event->id, 'season_member_id' => $member->id],
                ['status' => $answer],
            );
        }

        unset($this->events);
    }

    /**
     * Change the few words beside an answer already given; none clears them.
     */
    public function annotate(int $eventId, int $memberId, string $note): void
    {
        $event = $this->findEvent($eventId);
        $member = $this->findMember($memberId);

        if ($this->isAnsweringTooFast()) {
            return;
        }

        $note = mb_substr(Str::squish($note), 0, 140);

        $event->attendances()
            ->where('season_member_id', $member->id)
            ->update(['note' => $note === '' ? null : $note]);

        unset($this->events);
    }

    /**
     * Stop offering this name in this browser, and untie it from the signed-in
     * account if it was tied to it. What was written under it stays.
     */
    public function forget(int $memberId): void
    {
        $member = $this->findMember($memberId);

        if (Auth::check() && $member->user_id === Auth::id()) {
            $member->update(['user_id' => null]);
        }

        $this->memberIds = array_values(array_diff($this->memberIds, [$member->id]));
        $this->rememberInCookie();

        unset($this->members, $this->myMembers);
    }

    public function rendering(IlluminateView $view): void
    {
        // The leader comes here to see what the choir sees, and most of the
        // choir has no account: so the public header, not their own sidebar.
        $view->layout($this->isOwner ? 'layouts::app.main' : 'layouts::shell', [
            'title' => $this->eventId !== null
                ? $this->events->first()?->name.' – '.$this->seasonName
                : $this->seasonName,
            'noindex' => true,
        ]);
    }

    public function render(): IlluminateView
    {
        return view('livewire.pages.season-loan-view');
    }

    private function findEvent(int $eventId): SeasonEvent
    {
        /** @var SeasonEvent */
        return $this->season->events()->findOrFail($eventId);
    }

    private function findMember(int $memberId): SeasonMember
    {
        /** @var SeasonMember */
        return $this->season->members()->findOrFail($memberId);
    }

    /**
     * The member of this name, put on the season's list if it is new there, or
     * null when this visitor has added too many already.
     */
    private function findOrAddMember(string $name): ?SeasonMember
    {
        $member = $this->season->members()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();

        if ($member instanceof SeasonMember) {
            return $member;
        }

        $key = 'season-join:'.(Auth::id() ?? request()->ip());

        if (RateLimiter::tooManyAttempts($key, self::NAMES_PER_HOUR)) {
            return null;
        }

        RateLimiter::hit($key, 3600);

        /** @var SeasonMember */
        return $this->season->members()->createOrFirst(['name' => $name]);
    }

    /**
     * Count one more answer against this visitor, telling them if it is too many.
     */
    private function isAnsweringTooFast(): bool
    {
        $key = 'season-answer:'.(Auth::id() ?? request()->ip());

        if (RateLimiter::tooManyAttempts($key, self::ANSWERS_PER_MINUTE)) {
            $this->dispatch('toast', message: __('Too many answers at once. Please wait a moment.'), type: 'danger');

            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }

    /**
     * The names this browser wrote last time: the member tied to the signed-in
     * account, then those in this season's cookie.
     *
     * @return list<int>
     */
    private function rememberedMemberIds(Season $season): array
    {
        $cookie = request()->cookie($this->cookieName($season->id));
        $remembered = is_string($cookie) ? array_filter(explode(',', $cookie), ctype_digit(...)) : [];

        if (Auth::check()) {
            $own = $season->members()->where('user_id', Auth::id())->value('id');

            array_unshift($remembered, ...($own === null ? [] : [$own]));
        }

        $ids = array_slice(array_unique(array_map(intval(...), $remembered)), 0, self::REMEMBERED_NAMES);

        return array_values(array_intersect($ids, $season->members()->whereKey($ids)->pluck('id')->all()));
    }

    private function remember(SeasonMember $member): void
    {
        if (! in_array($member->id, $this->memberIds, true) && count($this->memberIds) < self::REMEMBERED_NAMES) {
            $this->memberIds[] = $member->id;
        }

        $this->rememberInCookie();

        // The first name a signed-in member writes is taken for their own and
        // known on any device from now on — unless it is already someone
        // else's, or this account already has one. The leader writes for others.
        if (Auth::check() && ! $this->isOwner && $member->user_id === null && $this->memberIds === [$member->id]
            && ! $this->season->members()->where('user_id', Auth::id())->exists()) {
            $member->update(['user_id' => Auth::id()]);
        }

        unset($this->members, $this->myMembers);
    }

    private function rememberInCookie(): void
    {
        Cookie::queue($this->memberIds === []
            ? Cookie::forget($this->cookieName())
            : Cookie::forever($this->cookieName(), implode(',', $this->memberIds), httpOnly: true));
    }

    private function cookieName(?int $seasonId = null): string
    {
        return 'season_member_'.($seasonId ?? $this->seasonId);
    }
}
