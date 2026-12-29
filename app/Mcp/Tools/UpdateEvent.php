<?php

namespace App\Mcp\Tools;

use App\Actions\Events\CheckDuplicateEventNames;
use App\Actions\Events\UpdateEventAction;
use App\Actions\Projects\PrefillFromShow;
use App\Actions\Projects\RequestLink;
use App\Mcp\Tools\Concerns\BuildsSyntheticRequests;
use App\Mcp\Tools\Concerns\FormatsEvents;
use App\Models\Event;
use App\Models\Events\Advisory;
use App\Models\Events\Show;
use App\Models\Project;
use App\Models\User;
use App\Scopes\LatestPublishedFirstScope;
use App\Support\Currency;
use App\Support\RecurringDates;
use App\Support\ShowHistory;
use App\Support\Validation\EventUpdateRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Partially update an event: send only the fields you are changing. Works on any event you can manage — for moderators and admins that is EVERY event on the platform, not just your own organizers (find slugs with list-all-events). Uses the same validation as the website. An event whose run ended more than 90 days ago is a historical record: organizers can no longer edit it (moderators and admins can) — create a new listing with create-event-draft instead. Show dates (dateArray) and run start/end dates (ongoing_config, always_config) are plain calendar dates "Y-m-d"; other datetimes are UTC "Y-m-d H:i:s" (embargo_date: local wall-clock time). Set showtype + dates before or together with tickets. Publishing is impossible from here — use submit-event-for-review when the draft is complete.')]
class UpdateEvent extends Tool
{
    use BuildsSyntheticRequests;
    use FormatsEvents;

    /**
     * Input keys the MCP surface never accepts: status transitions have
     * dedicated flows (submit/approve) and file uploads have attach tools.
     */
    protected const STRIPPED_KEYS = [
        'status', 'images', 'ranks', 'currentImages', 'deletedImages', 'archived', 'closingDate', 'published_at', 'rank', 'slug',
        // A run's own name, run type and festival left the website's form: genres (tags) cover them.
        'edition', 'run_type', 'festival',
        // The featured rank on What's New is an admin's call, on the website (SetFeaturedRank).
        'featured_rank', 'featured_decay_at',
    ];

    /**
     * What to do instead, per stripped key. Dropping these silently is what made
     * a rejected call look like the platform losing the edit: a caller trying to
     * extend a run by setting closingDate had its only field removed before
     * validation and got the bare "No updatable fields were provided".
     */
    protected const STRIPPED_KEY_ALTERNATIVES = [
        'closingDate' => 'closingDate is derived from the schedule — change the shows instead (dateArray for showtype "s", ongoing_config for "o", always_config for "a") and the closing date follows',
        'status' => 'status changes go through submit-event-for-review; an admin approves or rejects from there',
        'images' => 'use attach-event-image to add or replace an image',
        'ranks' => 'use attach-event-image, which takes the rank directly',
        'currentImages' => 'use attach-event-image to add or replace an image',
        'deletedImages' => 'use attach-event-image to replace the image at a rank',
        'archived' => 'archiving is not available from here',
        'published_at' => 'publishing is not available from here — use submit-event-for-review',
        'rank' => 'rank is set by admins on the website',
        'slug' => 'the slug is fixed once the event is created',
        'edition' => 'a run has no separate subtitle any more: put what tells it apart in the event name, e.g. "7 Paintings (Texas)"',
        'run_type' => 'run types (premiere, workshop) are no longer kept: say it in the description, or pick genres that fit',
        'festival' => 'festivals are no longer a separate field: say it in the description, or pick genres that fit',
        'featured_rank' => 'featuring an event on What\'s New is done by an admin on the website (the up arrow on its card)',
        'featured_decay_at' => 'the featured clock is set by featuring the event on the website',
    ];

    /**
     * The dateArray as the caller sent it, plus a count of the older show
     * days kept alongside it, for the live-edit preview. Null when no older
     * days were merged in.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $dateArrayPreview = null;

    public function handle(Request $request): Response
    {
        $this->dateArrayPreview = null; // a tool instance can serve several calls

        $user = $request->user();

        $stripped = array_values(array_intersect(
            array_keys($request->all()),
            self::STRIPPED_KEYS
        ));

        $input = collect($request->all())
            ->except(array_merge(self::STRIPPED_KEYS, ['event_slug', 'acknowledge_duplicate', 'confirm_live_edit', 'confirm_schedule_replace', 'replace_starter_text']))
            ->all();

        // The videos array is accepted as a real array here; the shared action
        // expects the web wizard's JSON-encoded string.
        if (isset($input['videos']) && is_array($input['videos'])) {
            $input['videos'] = json_encode($input['videos']);
        }

        // Currency is stored as an ISO 4217 code. A client sending a symbol
        // out of habit ("$", "A$", "₩") gets it mapped to the code rather
        // than bounced; anything unrecognised fails validation with a message
        // that says what shape is wanted.
        if (isset($input['tickets']) && is_array($input['tickets'])) {
            foreach ($input['tickets'] as $i => $tier) {
                if (is_array($tier) && isset($tier['currency'])) {
                    $input['tickets'][$i]['currency'] = Currency::normalize($tier['currency']);
                }
            }
        }

        // Asking to join a show is not a field of the listing.
        $join = collect($input)->only(['project_id', 'source_event_id'])->filter()->all();
        unset($input['project_id'], $input['source_event_id']);

        $slugValidated = $request->validate(['event_slug' => 'required|string']);

        $event = Event::withoutGlobalScope(LatestPublishedFirstScope::class)
            ->where('slug', $slugValidated['event_slug'])
            ->first();

        // One message whether the slug is unknown or the event is someone
        // else's — see GetEvent.
        if (! $event || ! $user->can('manage', $event)) {
            return Response::error('No event with that slug that you can edit. Slugs come from list-my-events.');
        }

        // "Delete these older show days" on its own: the schedule stays as it
        // is (its rows, as the calendar days they stand for) and the merge
        // below keeps the rest of the history, so the call goes through the
        // normal confirmations. Days, not the stored values: a stored
        // midnight in a schedule with timed rows is a real UTC instant (the
        // evening before in New York), while an incoming midnight means that
        // calendar date, so copying it would move the show a day.
        if (! empty($request->get('remove_older_show_days'))
            && ! isset($input['dateArray']) && ! isset($input['ongoing_config'])
            && $event->show_history
            && in_array($event->showtype, ['s', 'o'], true)) {
            $rowsTz = Show::validTimezone($event->timezone);
            $stored = $event->shows()->pluck('date');
            $rowsCurtain = Show::usesCurtainTimes($stored);
            $input['dateArray'] = $stored
                ->map(fn ($d) => Show::localDay($d, $rowsTz, $rowsCurtain)) // plain dates, as a caller sends them
                ->unique()->values()->all();
            $input['showtype'] ??= $event->showtype;
        }

        // A tier sent without a currency takes the currency of the event's
        // location country — a Singapore event priced in SGD without the
        // client having to know that — and USD for remote events. This is
        // the same default the web wizard applies (tickets.vue).
        if (isset($input['tickets']) && is_array($input['tickets'])) {
            $default = Currency::forCountry($event->location?->country) ?? Currency::DEFAULT;
            foreach ($input['tickets'] as $i => $tier) {
                if (is_array($tier) && ($tier['currency'] ?? '') === '') {
                    $input['tickets'][$i]['currency'] = $default;
                }
            }
        }

        // Same rule as HostEventController::assertEditable(): a published
        // event closed for more than Event::EDIT_WINDOW_DAYS is a historical
        // record that only staff may change. Inside the window a finished
        // run is still editable — Show::saveShows() keeps its past shows
        // from being erased meanwhile.
        if ($event->isEditLockedFor($user)) {
            return Response::error(self::EDIT_LOCKED_MESSAGE);
        }

        // Site rule: once submitted, an event is locked until an admin
        // approves or rejects it (moderators can still edit).
        if ($event->isInReviewFor($user)) {
            return Response::error(Event::IN_REVIEW_MESSAGE);
        }

        // A specific-dates or ongoing event must keep at least one show — the web
        // wizard enforces this too. "Remove all the dates" (an empty dateArray)
        // would otherwise fail with an opaque validation error; return an
        // actionable one so the client asks what should replace the old dates.
        // Exception: an ongoing event sending an (empty) dateArray alongside a
        // real ongoing_config is fine — the recurrence expands into the dates
        // below, so let it through rather than rejecting a valid recipe.
        $resolvedShowtypeRaw = $input['showtype'] ?? $event->showtype;
        $hasOngoingRecipe = $resolvedShowtypeRaw === 'o' && ! empty($input['ongoing_config']);
        if (array_key_exists('dateArray', $input)
            && is_array($input['dateArray'])
            && count($input['dateArray']) === 0
            && in_array($resolvedShowtypeRaw, ['s', 'o'], true)
            && ! $hasOngoingRecipe) {
            return Response::json([
                'error' => 'empty_schedule',
                'message' => 'An event needs at least one date — it cannot have an empty schedule. Ask the user which dates should replace the current ones, then send those.',
            ]);
        }

        // The sent dates as the calendar days they stand for, read once here,
        // before anything adds stored or history days to the list. A bad
        // timezone reads as UTC here and is refused below.
        $sentTz = Show::validTimezone(is_string($input['timezone'] ?? null) ? $input['timezone'] : ($event->timezone ?? 'UTC'));
        if (isset($input['dateArray']) && is_array($input['dateArray'])) {
            // A value at exactly midnight UTC can mean two different days: a
            // plain date in the older form, or a real curtain time (6 PM
            // Chicago in winter is 00:00 UTC). Where the two readings
            // disagree, ask instead of guessing.
            $ambiguous = $this->ambiguousMidnights($input['dateArray'], $sentTz);
            if ($ambiguous !== []) {
                return Response::json([
                    'error' => 'ambiguous_dates',
                    'message' => 'These dateArray values are exactly midnight UTC, which in '.$sentTz.' could mean that date or the evening before: '.implode(', ', $ambiguous).'. Send each show day as a plain date "Y-m-d" (curtain times go in show_times) and try again.',
                    'ambiguous_dates' => $ambiguous,
                ]);
            }

            $input['dateArray'] = $this->sentDays($input['dateArray'], $sentTz);
        }

        // Run bounds are days too: read them the same way, so a plain date or a
        // midnight means that date rather than the evening before in the Americas.
        foreach (['ongoing_config.startDate', 'ongoing_config.endDate', 'always_config.endDate'] as $key) {
            $bound = data_get($input, $key);
            if (is_string($bound) && ($noon = $this->sentBound($bound, $sentTz)) !== null) {
                data_set($input, $key, $noon);
            }
        }

        $validator = Validator::make(
            $input,
            collect(EventUpdateRules::rules($event->timezone))->except(self::STRIPPED_KEYS)->all(),
            EventUpdateRules::messages(),
            EventUpdateRules::attributes()
        );

        if ($validator->fails()) {
            return Response::json([
                'error' => 'validation_failed',
                'errors' => $validator->errors(),
            ]);
        }

        $validated = $validator->validated();

        if (empty($validated) && $join === []) {
            // Say which fields were dropped and what replaces them, rather than
            // implying nothing was sent — the caller did send something.
            if ($stripped !== []) {
                return Response::json([
                    'error' => 'fields_not_editable_here',
                    'message' => 'None of the fields you sent can be set through this tool: '.implode(', ', $stripped).'. '
                        .implode('. ', array_map(
                            fn ($key) => ucfirst(self::STRIPPED_KEY_ALTERNATIVES[$key] ?? $key.' is not editable here'),
                            $stripped
                        )).'.',
                    'rejected_fields' => $stripped,
                ]);
            }

            return Response::error('No updatable fields were provided.');
        }

        // A malformed timezone would otherwise throw uncaught deep in Carbon
        // (recurrence expansion, the past-date guard, day collapsing) and 500.
        // Reject it here as a clean validation error. DateTimeZone accepts exactly
        // the identifiers Carbon can parse, so this rejects only genuinely-bad
        // values, not BC aliases.
        if (isset($validated['timezone'])) {
            try {
                new \DateTimeZone($validated['timezone']);
            } catch (\Exception $e) {
                return Response::json([
                    'error' => 'validation_failed',
                    'errors' => ['timezone' => ['That is not a recognized timezone. Use an IANA name like "America/New_York".']],
                ]);
            }
        }

        // A schedule change only takes effect alongside `showtype` — that is what
        // drives the shared save-shows path. A client that sends dates but omits
        // showtype (common once the event already has one) would otherwise get a
        // silent no-op while the tool still reports success. Default to the
        // event's current showtype so the change actually applies.
        $changesSchedule = isset($validated['dateArray'])
            || isset($validated['ongoing_config'])
            || isset($validated['always_config']);

        // ...but only a show type this tool understands can be defaulted in.
        // An event with no showtype yet has nothing to default to (the old
        // `!== null` check just skipped the assignment, so the schedule was
        // dropped and the tool still said "Event updated"). A legacy 'l'
        // (limited) event is worse: 'l' would reach Show::saveShows, whose 'l'
        // branch throws away the supplied dates and collapses the schedule to a
        // single sentinel show six months out. The website silently rewrites 'l'
        // to 's' when the wizard opens one; make the caller choose explicitly
        // instead, because here it is a live event being rewritten.
        if ($changesSchedule
            && ! isset($validated['showtype'])
            && ! in_array($event->showtype, ['s', 'o', 'a'], true)) {
            return Response::json([
                'error' => 'showtype_required',
                'message' => $event->showtype === null
                    ? 'This event has no show type yet, so a schedule cannot be saved. Send showtype ("s" for a list of specific dates, "o" for a recurring run, "a" for always available) together with the dates.'
                    : 'This event still uses the retired "'.$event->showtype.'" (limited) show type, which has no schedule editor — sending dates without a showtype would silently discard them. Send an explicit showtype ("s" for a list of specific dates, "o" for a recurring run, "a" for always available) together with the schedule. The website performs the same conversion when one of these events is opened in the wizard. Note that setting showtype replaces the existing shows, so include every date you want to keep.',
                'current_showtype' => $event->showtype,
            ]);
        }

        if ($changesSchedule && ! isset($validated['showtype'])) {
            $validated['showtype'] = $event->showtype;
        }

        $resolvedShowtype = $validated['showtype'] ?? $event->showtype;

        // A schedule recipe only applies to its own show type: Show::updateEvent
        // reads ongoing_config only for 'o' and always_config only for 'a'. A
        // mismatched config used to be accepted and then quietly dropped — the
        // tool answered "Event updated." with the field listed in updated_fields
        // while the schedule was untouched, and for an always-available event it
        // also reset closingDate to a default six months out. Name the field that
        // actually applies instead.
        [$sentConfig, $configType] = match (true) {
            isset($validated['ongoing_config']) && $resolvedShowtype !== 'o' => ['ongoing_config', 'o'],
            isset($validated['always_config']) && $resolvedShowtype !== 'a' => ['always_config', 'a'],
            default => [null, null],
        };

        if ($sentConfig !== null) {
            $field = match ($resolvedShowtype) {
                's' => 'dateArray (the full list of show dates)',
                'o' => 'ongoing_config',
                'a' => 'always_config',
                default => 'dateArray',
            };

            return Response::json([
                'error' => 'showtype_mismatch',
                'message' => "This event's show type is \"{$resolvedShowtype}\" (".$this->showtypeLabel($resolvedShowtype)."), and {$sentConfig} only applies to show type \"{$configType}\". To change this event's schedule, send {$field}. To convert the event to \"{$configType}\" instead, send showtype=\"{$configType}\" in the same call — that REPLACES the existing shows, so confirm it with the user first.",
                'current_showtype' => $resolvedShowtype,
                'use_field' => $field,
            ]);
        }

        // Server-side recurrence expansion: for an ongoing ('o') event the caller
        // may send just the ongoing_config recipe (startDate/endDate/daysOfWeek)
        // and let us materialise the concrete show days — deterministic date math
        // instead of the model enumerating (and miscounting) every occurrence. An
        // explicit dateArray still wins, so a caller can hand-pick dates or carve
        // out exceptions by sending the full list instead.
        $fromRecipe = false;
        if ($resolvedShowtype === 'o'
            && empty($validated['dateArray'])
            && isset($validated['ongoing_config'])) {
            $fromRecipe = true;
            $cfg = $validated['ongoing_config'];
            if (! empty($cfg['startDate']) && ! empty($cfg['endDate']) && ! empty($cfg['daysOfWeek'])) {
                $tz = Show::validTimezone($validated['timezone'] ?? $event->timezone ?? 'UTC');

                try {
                    $validated['dateArray'] = RecurringDates::expand($cfg['daysOfWeek'], $cfg['startDate'], $cfg['endDate'], $tz);
                } catch (\RangeException $e) {
                    return Response::json([
                        'error' => 'schedule_too_long',
                        'message' => 'That recurrence would create more than '.RecurringDates::MAX_OCCURRENCES.' shows — almost always a wrong end year. Check the end date with the user and try again.',
                    ]);
                }

                // The expanded list skipped validation, so apply its row
                // ceiling here: days from a year ago on are stored one row
                // each, and those are capped (EventUpdateRules, dateArray).
                if (Show::countRowDays($validated['dateArray'], $tz) > Show::MAX_ROWS) {
                    return Response::json([
                        'error' => 'schedule_too_long',
                        'message' => 'That recurrence would create more than '.Show::MAX_ROWS.' shows from the last year on, which is almost always a wrong end year. Check the end date with the user and try again.',
                    ]);
                }
            }
        }

        // A specific/ongoing schedule must resolve to at least one show. Reject an
        // empty schedule when the caller is actually setting it — either a
        // recurrence that came out empty (ongoing_config given), or a switch INTO
        // s/o with no dates (which would flip showtype while the old shows survive,
        // leaving type and shows describing different schedules). A bare showtype
        // echo on the SAME type is left alone: saveShows treats it as a harmless
        // no-op and preserves the existing shows and recurrence rule. (A show-less
        // draft that stays its current type with no dates is a normal work-in-
        // progress, caught later at submit — not corruption — so it is allowed.)
        $scheduleEmpty = in_array($resolvedShowtype, ['s', 'o'], true) && empty($validated['dateArray']);
        $showtypeChanging = isset($validated['showtype']) && $validated['showtype'] !== $event->showtype;
        if ($scheduleEmpty && (isset($validated['ongoing_config']) || $showtypeChanging)) {
            return Response::json([
                'error' => 'empty_schedule',
                'message' => 'A specific-date or ongoing event needs at least one date. Provide the dates — or, for an ongoing run, a complete ongoing_config (startDate, endDate, daysOfWeek) the server can expand — and try again.',
            ]);
        }

        // Older show days (more than a year old, the compact show history)
        // stay unless the caller says otherwise. An assistant cannot echo
        // back a run open daily since 1977, 18,000 dates, so "dateArray is
        // the whole schedule" would quietly delete that history on the first
        // edit. Here the older part of the schedule becomes: the history,
        // minus any day named in remove_older_show_days. Two more rules keep
        // a recipe honest:
        // - an ongoing_config expansion does not add days older than a year
        //   that are not already history days: a recipe started on the run's
        //   first day would otherwise refill every closure (every Christmas
        //   since 1980) as shows. An explicit dateArray may still add them.
        // - a day named for removal is removed from the whole list, not just
        //   from the history appended to it.
        // replace_older_show_days=true makes the list mean exactly what it
        // says. Only for a schedule of the same dated type: a type switch
        // replaces everything, as before.
        $olderDaysNotAdded = 0;
        if (isset($validated['dateArray']) && is_array($validated['dateArray'])
            && $event->show_history
            && in_array($resolvedShowtype, ['s', 'o'], true)
            && $resolvedShowtype === $event->showtype
            && ! $request->get('replace_older_show_days')) {
            $mergeTz = Show::validTimezone($validated['timezone'] ?? $event->timezone ?? 'UTC');
            $cutoff = Show::historyCutoff($mergeTz);
            $historyDays = ShowHistory::days($event->show_history);
            $historySet = array_fill_keys($historyDays, true);
            // Days already stored as rows are real shows too, however old
            // (rows wait for the weekly fold, and a finished run keeps its
            // newest day as a row for good): a recipe keeps them.
            $rowsTz = Show::validTimezone($event->timezone ?? $mergeTz);
            $storedRows = $event->shows()->pluck('date');
            $storedCurtain = Show::usesCurtainTimes($storedRows);
            $rowDaySet = array_fill_keys($storedRows->map(fn ($d) => Show::localDay($d, $rowsTz, $storedCurtain))->all(), true);
            $remove = array_fill_keys(array_map('strval', (array) ($request->get('remove_older_show_days') ?? [])), true);

            $sentDates = [];
            foreach ($validated['dateArray'] as $date) {
                try {
                    $day = Show::localDay($date, $mergeTz);
                } catch (\Throwable) {
                    $sentDates[] = $date; // malformed: validation already had its say

                    continue;
                }
                if (isset($remove[$day]) || isset($historySet[$day])) {
                    continue; // removed, or re-added from the history below
                }
                if ($fromRecipe && $day < $cutoff && ! isset($rowDaySet[$day])) {
                    $olderDaysNotAdded++;

                    continue;
                }
                $sentDates[] = $date;
            }

            $kept = 0;
            $removed = [];
            $merged = $sentDates;
            foreach ($historyDays as $day) {
                if (isset($remove[$day])) {
                    $removed[] = $day;
                } else {
                    $merged[] = $day.' 00:00:00';
                    $kept++;
                }
            }
            $validated['dateArray'] = $merged;

            // What a live-edit preview shows instead of the merged list: tens
            // of thousands of kept days would bury the change being confirmed.
            $this->dateArrayPreview = [
                'dates' => count($sentDates) > 60
                    ? ['count' => count($sentDates), 'first' => min($sentDates), 'last' => max($sentDates)]
                    : $sentDates,
                'older_days_kept' => $kept,
                'older_days_removed' => $removed,
            ] + ($olderDaysNotAdded > 0 ? ['older_days_not_added' => $olderDaysNotAdded] : []);
        }

        // One show per calendar day: the web wizard's date picker can't select a
        // day twice, so collapse any datetimes that land on the same day (in the
        // event's timezone) to a single show. The time-of-day belongs in the
        // free-text show_times field, not in duplicate shows.
        if (isset($validated['dateArray']) && is_array($validated['dateArray'])) {
            $tz = Show::validTimezone($validated['timezone'] ?? $event->timezone ?? 'UTC');
            $validated['dateArray'] = $this->collapseToOneShowPerDay($validated['dateArray'], $tz);
        }

        // Past-date guard, mirroring the web calendar's lookback policy: admins
        // may backfill HISTORICAL shows (the web date picker lets them pick up to
        // Show::STAFF_LOOKBACK_YEARS back), while everyone else is limited to today or later. Only
        // NEW dates before that floor are rejected — for a regular user any past
        // day, for an admin only a day older than that window, which is almost
        // always a wrong year rather than an intended historical date. Existing
        // shows on a past day are always preserved (a running event legitimately
        // has past occurrences); offenders are named so the caller can correct them.
        if (! empty($validated['dateArray']) && is_array($validated['dateArray'])) {
            $tz = Show::validTimezone($validated['timezone'] ?? $event->timezone ?? 'UTC');
            $floor = $user->isAdmin()
                ? \Illuminate\Support\Carbon::now($tz)->subYears(Show::STAFF_LOOKBACK_YEARS)->toDateString()
                : \Illuminate\Support\Carbon::now($tz)->toDateString();
            // Already-saved shows are recognised by their local DAY, not the
            // exact datetime: the stored time is a convention (noon local,
            // Show::targetDatesFor) the caller need not reproduce, and rows
            // written before that convention carry the curtain time.
            $existingRows = $event->shows()->pluck('date');
            $curtainTimes = Show::usesCurtainTimes($existingRows);
            // Stored rows read in the timezone they were written for (the
            // event's current one), as Show::saveShows() reads them, even when
            // this call changes it. Days in the compact show history (older
            // than a year) are already-saved shows too.
            $storedTz = Show::validTimezone($event->timezone ?? $tz);
            $existingDays = array_fill_keys(
                $existingRows->map(fn ($d) => Show::localDay($d, $storedTz, $curtainTimes))
                    ->merge(ShowHistory::days($event->show_history))
                    ->all(),
                true
            );
            $tooFarBack = [];
            foreach ($validated['dateArray'] as $datetime) {
                try {
                    // localDay, not a plain UTC->tz shift: an incoming midnight
                    // means that calendar date (see the tool description), and
                    // shifting it named yesterday in every US timezone, so a
                    // regular user could not add today.
                    $day = Show::localDay($datetime, $tz);
                } catch (\Throwable $e) {
                    continue; // malformed values are handled by field validation
                }
                if (isset($existingDays[$day])) {
                    continue; // already-saved show — leave it be
                }
                if ($day < $floor) {
                    $tooFarBack[] = $day;
                }
            }
            if (! empty($tooFarBack)) {
                $tooFarBack = array_values(array_unique($tooFarBack));
                sort($tooFarBack);

                $limit = $user->isAdmin()
                    ? 'more than '.Show::STAFF_LOOKBACK_YEARS.' years in the past'
                    : 'in the past';

                return Response::json([
                    'error' => 'past_dates',
                    'message' => 'These dates are '.$limit.' ('.$tz.'): '.implode(', ', $tooFarBack).'. That is almost always a wrong year or a misresolved relative date — check it with the user and try again.',
                    'past_dates' => $tooFarBack,
                ]);
            }
        }

        // Destructive-replace guard: deleting existing shows (a showtype switch,
        // or a dateArray that drops dates) is irreversible — shows are hard-
        // deleted. Require an explicit confirmation first so a client can never
        // silently wipe a schedule.
        $showsRemoved = $this->showsThatWouldBeRemoved($event, $validated);
        if ($showsRemoved > 0 && ! $request->get('confirm_schedule_replace')) {
            return Response::json([
                'action_required' => 'confirm_schedule_replace',
                'message' => "This change deletes {$showsRemoved} existing show(s), which cannot be undone. Show the user exactly what will be removed, get their explicit confirmation, then call this tool again with the same arguments plus confirm_schedule_replace=true.",
                'event' => $this->eventSummary($event),
                'existing_shows' => $event->shows()->count() + ShowHistory::count($event->show_history),
                'shows_to_remove' => $showsRemoved,
            ]);
        }

        if ($event->renameNeedsReviewFor($user, $validated['name'] ?? null)) {
            return Response::error(Event::RENAME_NEEDS_REVIEW_MESSAGE);
        }

        // Duplicate-name guard, same as the web flow.
        if (isset($validated['name']) && $validated['name'] !== $event->name && ! $request->get('acknowledge_duplicate')) {
            $duplicates = app(CheckDuplicateEventNames::class)->handle($validated['name'], $event->id, $request->user(), $event->sameShowIds());
            if ($duplicates) {
                return Response::json([
                    'error' => 'duplicate_name',
                    'message' => 'An event with a similar name already exists. Ask the user how to proceed; to use the name anyway, call this tool again with acknowledge_duplicate=true.',
                    'duplicateEvents' => $duplicates,
                ]);
            }
        }

        // Tickets attach to shows — make the dependency explicit for agents.
        if (isset($validated['tickets']) && ! isset($validated['showtype']) && $event->shows()->doesntExist()) {
            return Response::error('This event has no dates yet. Set showtype and the schedule (dateArray / ongoing_config / always_config) before or together with tickets.');
        }

        // The web wizard computes hasLocation client-side from the attendance
        // type; mirror that so in-person/remote state stays consistent.
        if (isset($validated['attendance_type_id']) && ! isset($validated['hasLocation'])) {
            $validated['hasLocation'] = $validated['attendance_type_id'] == 1;
        }

        // The wizard adds advisory chips automatically from the yes/no answers
        // ("Sexual Content"/"No Sexual Content", "Wheelchair Accessible"/...).
        // Mirror that so MCP events carry the same advisory data as wizard ones.
        $this->applyAutoChips($validated, $event);

        // Staff finishing someone else's unfinished draft: the words already in
        // it are kept. A text field that has text takes text that still holds
        // it (added to); replacing it takes the user's say-so, and only a real
        // true counts ("false" as a string is not one). Live events have their
        // own before-and-after below; submitted and rejected ones are the
        // review queue's; the organizer's own team and Worker's crawler drafts
        // are theirs to rewrite.
        if ($this->keepsStarterText($event, $user)
            && filter_var($request->get('replace_starter_text'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true
            && ($kept = $this->starterTextReplaced($event, $validated)) !== []) {
            $event->loadMissing('user:id,name');

            return Response::json([
                'action_required' => 'replace_starter_text',
                'message' => 'This unfinished draft was started by '.($event->user?->name ?? 'someone else').' on '.$event->created_at?->toDateString()
                    .'. Keep the words already in it: send text that still contains what is there (add to it, do not rewrite it). Only if the user asks to replace it, show them the current text below, get their explicit OK, then call again with replace_starter_text=true.',
                'event' => $this->eventSummary($event),
                'current_text' => $kept,
            ]);
        }

        // Editing a LIVE (published/embargoed) event applies immediately, so
        // require an explicit confirmation after showing the user what changes.
        if (in_array($event->status, Event::LIVE_STATUSES, true) && ! $request->get('confirm_live_edit')) {
            return Response::json([
                'action_required' => 'confirm_live_edit',
                'message' => 'This event is LIVE — these changes take effect immediately, with no review step. Show the user exactly what will change (current vs proposed below), get their explicit confirmation, then call this tool again with the same arguments plus confirm_live_edit=true.',
                'event' => $this->eventSummary($event),
                'proposed_changes' => $this->changePreview($event, $validated),
            ]);
        }

        // The shared action mirrors the wizard, where `location` always arrives
        // in its own step: when location is present it skips the top-level
        // mass-assign. MCP clients may combine everything in one call, so apply
        // location separately from the other fields.
        $location = $validated['location'] ?? null;
        $rest = collect($validated)->except('location')->all();
        $preservedPastDates = [];
        $rejectedPastDates = [];
        $embargoRefused = false;

        if ($rest !== []) {
            $updateAction = app(UpdateEventAction::class);
            try {
                $event = $updateAction->handle(
                    $event,
                    $rest,
                    $this->syntheticRequest($rest, $user)
                );
            } catch (\Illuminate\Validation\ValidationException $e) {
                // Raised when the saved schedule as a whole would be too big
                // (Show::saveShows, under the event lock) or a Go Live date
                // would land after the last show (checked before any write).
                // The schedule is left as it was.
                return Response::json([
                    'error' => 'validation_failed',
                    'errors' => $e->errors(),
                ]);
            }
            $preservedPastDates = $updateAction->preservedPastDates;
            $rejectedPastDates = $updateAction->rejectedPastDates;
            $embargoRefused = $updateAction->embargoRefused;
        }

        if ($location !== null) {
            $event = app(UpdateEventAction::class)->handle(
                $event,
                ['location' => $location],
                $this->syntheticRequest(['location' => $location], $user)
            );
        }

        $joined = $join !== [] ? $this->askToJoin($event, $join, $user) : null;

        if ($joined instanceof Response) {
            return $joined;
        }

        $readiness = $this->readiness($event->load([
            'shows', 'tickets', 'location', 'advisories', 'contentAdvisories', 'mobilityAdvisories',
            'contactLevels', 'interactive_level', 'category', 'genres', 'remotelocations', 'images', 'organizer',
        ]));

        // Keep the wizard step marker (packed into `status`) in sync so the
        // draft opens on the first unfinished step when viewed on the website.
        $this->syncWizardStep($event, $readiness);

        $payload = [
            'message' => 'Event updated.',
            ...($joined ? ['joining' => $joined] : []),
            'event' => $this->eventSummary($event),
            'updated_fields' => array_keys($validated),
            // The rest of the call applied, but these were dropped — saying so
            // beats letting the caller assume everything it sent took effect.
            ...($stripped === [] ? [] : ['ignored_fields' => $stripped]),
            // Days older than a year the recipe would have added but were not
            // in the history (closures): left out, see the merge above.
            ...($olderDaysNotAdded > 0 ? ['older_days_not_added' => $olderDaysNotAdded.' days older than a year that the recipe covers were not added, because they are not in this run\'s history (closures). To add old days, send them in dateArray.'] : []),
            // Only staff can remove a show that's already happened — Show::
            // saveShows() kept these instead of deleting them. Same reasoning
            // as ignored_fields: don't let the caller assume its requested
            // schedule was applied exactly as sent.
            // Capped at 50 with a total: a run with decades of history can
            // put thousands here.
            ...($preservedPastDates === [] ? [] : ['preserved_past_dates' => array_slice($preservedPastDates, 0, 50)]
                + (count($preservedPastDates) > 50 ? ['preserved_past_dates_total' => count($preservedPastDates)] : [])),
            // The mirror: dates in the past the caller asked to CREATE and did
            // not get. The pre-check above catches these first in the ordinary
            // case, so this is the floor under it — and when the floor is what
            // fired, "Event updated." with dateArray in updated_fields would
            // have the caller believe a show exists that does not.
            ...($rejectedPastDates === [] ? [] : ['rejected_past_dates' => array_slice($rejectedPastDates, 0, 50)]
                + (count($rejectedPastDates) > 50 ? ['rejected_past_dates_total' => count($rejectedPastDates)] : [])),
            // A published event whose run has ended cannot be embargoed by a
            // non-moderator (lifting it again is how an event announces
            // itself to followers), and the date was not stored.
            ...($embargoRefused ? ['embargo_not_applied' => 'This event\'s run has already ended, so the embargo was refused and embargo_date was not stored. Add upcoming dates in the same call to embargo a new run; only admins and moderators can embargo a finished event.'] : []),
            'readiness' => $readiness,
            'missing' => collect($readiness)->reject(fn ($ok) => $ok)->keys()->values(),
        ];

        // Where the website's wizard will resume this draft (null for a
        // published/in-review event, which does not reopen in the wizard). The
        // wizard treats an event as remote unless it is in-person or already
        // has a location — mirror that so step 5 reports Remote vs Location.
        $isRemote = ! ($event->attendance_type_id === 1 || $event->hasLocation);
        if (($resumeAt = $this->webResumeStep($event->status, $isRemote)) !== null) {
            $payload['web_wizard_resumes_at'] = $resumeAt;
        }

        return Response::json($payload);
    }

    /**
     * Each sent date as "Y-m-d 00:00:00", the local calendar day it names
     * (the form the rest of this tool and Show::saveShows() read as a date).
     *
     * A plain "Y-m-d" is that date. A "Y-m-d H:i:s" is a UTC instant, except
     * that exactly midnight means that date when no other value in the list
     * carries a real time (the older form assistants were told to use). A
     * midnight whose two readings land on different local days never gets
     * here: ambiguousMidnights() refuses it first, so this only decides
     * values where both readings agree. Anything else is left for
     * validation to refuse.
     *
     * @param  array<int, mixed>  $dates
     * @return array<int, mixed>
     */
    protected function sentDays(array $dates, string $tz): array
    {
        $exactly = fn ($d, string $format) => is_string($d) && ($parsed = \DateTime::createFromFormat('!'.$format, $d)) !== false && $parsed->format($format) === $d;
        $isDate = fn ($d) => $exactly($d, 'Y-m-d');
        $isInstant = fn ($d) => $exactly($d, 'Y-m-d H:i:s');
        $curtainTimes = Show::usesCurtainTimes(array_filter($dates, $isInstant));

        return array_map(function ($date) use ($tz, $curtainTimes, $isDate, $isInstant) {
            if ($isDate($date)) {
                return $date.' 00:00:00';
            }

            return $isInstant($date) ? Show::localDay($date, $tz, $curtainTimes).' 00:00:00' : $date;
        }, $dates);
    }

    /**
     * The dateArray values that read as two different days: an exact
     * midnight "Y-m-d H:i:s" whose UTC date (the older plain-date form) is
     * not its local day in $tz (a real UTC instant). Refused whatever else is
     * in the list: beside real times it could still be a stored midnight
     * copied back from get-event, and reading it as an instant would move
     * that show a day. Zones at or ahead of UTC never disagree.
     *
     * @param  array<int, mixed>  $dates
     * @return array<int, string>
     */
    protected function ambiguousMidnights(array $dates, string $tz): array
    {
        $instants = array_values(array_filter($dates, fn ($d) => is_string($d)
            && ($parsed = \DateTime::createFromFormat('!Y-m-d H:i:s', $d)) !== false
            && $parsed->format('Y-m-d H:i:s') === $d));

        return array_values(array_filter($instants, fn ($d) => substr($d, 11) === '00:00:00'
            && Show::localDay($d, $tz, true) !== substr($d, 0, 10)));
    }

    /**
     * A run bound (ongoing_config startDate/endDate, always_config endDate) as
     * noon of the day it names in $tz, in UTC "Y-m-d H:i:s", the form the
     * wizard sends. A plain "Y-m-d" or an exact midnight is that date; any
     * other time is a real UTC instant and keeps its local day. Null for a
     * value in neither form, left for validation to refuse.
     */
    protected function sentBound(string $value, string $tz): ?string
    {
        foreach (['Y-m-d', 'Y-m-d H:i:s'] as $format) {
            $parsed = \DateTime::createFromFormat('!'.$format, $value);
            if ($parsed !== false && $parsed->format($format) === $value) {
                return Show::atLocalNoon(strlen($value) === 10 ? $value.' 00:00:00' : $value, $tz);
            }
        }

        return null;
    }

    /**
     * Collapse a UTC datetime list to one entry per calendar day (in the given
     * timezone), keeping the first occurrence of each day. A show on EI
     * represents a day — the wizard's calendar cannot select the same day twice
     * and the time-of-day lives in the free-text show_times field — so multiple
     * datetimes on one day must not create multiple shows.
     *
     * @param  array<int, mixed>  $dateArray
     * @return array<int, mixed>
     */
    protected function collapseToOneShowPerDay(array $dateArray, string $timezone): array
    {
        $seen = [];
        $result = [];

        foreach ($dateArray as $datetime) {
            try {
                // Same midnight-means-that-date rule as the past-date guard.
                $day = Show::localDay($datetime, $timezone);
            } catch (\Throwable $e) {
                // Leave a malformed value in place; validation rejects it upstream.
                $result[] = $datetime;

                continue;
            }

            if (! isset($seen[$day])) {
                $seen[$day] = true;
                $result[] = $datetime;
            }
        }

        return $result;
    }

    /**
     * How many existing shows a schedule change would delete. A showtype switch
     * wipes every show; a same-type dateArray drops shows whose datetime is not
     * in the new list. Shows are hard-deleted, so this gates irreversible
     * replacements behind a confirmation.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function showsThatWouldBeRemoved(Event $event, array $validated): int
    {
        if ($event->shows()->count() === 0) {
            return 0;
        }

        // Old show days kept in the compact history count as shows too: a
        // save can drop them just the same.
        $historyDays = ShowHistory::days($event->show_history);

        // Switching show type wipes all shows (the ticket tiers stay on the event).
        if (isset($validated['showtype']) && $validated['showtype'] !== $event->showtype) {
            return $event->shows()->count() + count($historyDays);
        }

        $showtype = $validated['showtype'] ?? $event->showtype;

        // The sentinel types — 'a' (always available) and the retired 'l' — keep
        // exactly ONE show standing in for the closing date, so re-saving swaps
        // that sentinel for a new one and loses nothing. But an event of these
        // types that still carries a real multi-show schedule (legacy data)
        // collapses down to that single show, and this used to report 0 and skip
        // the confirmation entirely.
        if (in_array($showtype, ['a', 'l'], true)) {
            return max(0, $event->shows()->count() - 1);
        }

        // Same specific/ongoing type with a new date list: shows whose DAY is
        // not in it drop. By local day, like Show::saveShows() itself — a
        // list that names the same days at different times removes nothing,
        // so it must not demand a confirmation for a deletion that won't happen.
        if (isset($validated['dateArray']) && in_array($showtype, ['s', 'o'], true)) {
            $tz = Show::validTimezone($validated['timezone'] ?? $event->timezone ?? 'UTC');
            $keptDays = collect($validated['dateArray'])
                ->map(function ($d) use ($tz) {
                    try {
                        return Show::localDay($d, $tz);
                    } catch (\Throwable $e) {
                        return null;
                    }
                })
                ->filter()
                ->flip()
                ->all();

            $rows = $event->shows()->pluck('date');
            $curtainTimes = Show::usesCurtainTimes($rows);
            // Stored rows in the timezone they were written for, as saveShows reads them.
            $storedTz = Show::validTimezone($event->timezone ?? $tz);

            return $rows
                ->map(fn ($d) => Show::localDay($d, $storedTz, $curtainTimes))
                ->merge($historyDays)
                ->unique()
                ->reject(fn ($day) => isset($keptDays[$day]))
                ->count();
        }

        return 0;
    }

    /**
     * Mirror the wizard's automatic advisory chips: answering the sexual-content
     * question adds "Sexual Content"/"No Sexual Content" to the content
     * advisories, and the wheelchair question adds "Wheelchair Accessible"/
     * "Partially Wheelchair Accessible"/"Not Wheelchair Accessible" to the
     * mobility advisories (replacing the other chip if the answer changed).
     */
    protected function applyAutoChips(array &$validated, Event $event): void
    {
        if (isset($validated['advisories']['sexual'])) {
            $validated['contentAdvisories'] = $this->mergeChip(
                $validated['contentAdvisories'] ?? $event->contentAdvisories->map(fn ($a) => ['name' => $a->name])->values()->all(),
                $validated['advisories']['sexual'] ? 'Sexual Content' : 'No Sexual Content',
                self::SEXUAL_CHIP_SLUGS
            );
        }

        if (($wheelchairLevel = Advisory::levelFromInput($validated, $event->advisories?->wheelchairLevel())) !== null) {
            $validated['mobilityAdvisories'] = $this->mergeChip(
                $validated['mobilityAdvisories'] ?? $event->mobilityAdvisories->map(fn ($a) => ['name' => $a->name])->values()->all(),
                Advisory::WHEELCHAIR_CHIPS[$wheelchairLevel],
                self::WHEELCHAIR_CHIP_SLUGS
            );
        }
    }

    protected function mergeChip(array $advisories, string $chipName, array $chipSlugs): array
    {
        $withoutChips = collect($advisories)
            ->reject(fn ($a) => in_array(\Illuminate\Support\Str::slug($a['name'] ?? ''), $chipSlugs))
            ->values();

        return $withoutChips->push(['name' => $chipName])->all();
    }

    /**
     * Whether this caller is finishing an unfinished draft someone outside its
     * organizer's team started: staff, on a draft that isn't Worker's crawler's.
     */
    protected function keepsStarterText(Event $event, User $user): bool
    {
        $crawler = (int) config('ei.crawler_user_id');

        // A draft is anything not yet sent in: not live, submitted or rejected
        // (the wizard's step markers included).
        $draft = ! in_array($event->status, [...Event::LIVE_STATUSES, Event::STATUS_IN_REVIEW, Event::STATUS_REJECTED], true);

        return $draft
            && ! $event->held_for_staff
            && ! ($crawler && $event->user_id === $crawler)
            && $event->user_id !== $user->id
            && ! ($event->organizer && $user->belongsToOrganization($event->organizer));
    }

    /**
     * The text already in it that this call would lose: each text field they filled in
     * that the new value no longer contains (spacing aside), with their words.
     *
     * @return array<string, string>
     */
    protected function starterTextReplaced(Event $event, array $validated): array
    {
        $plain = fn ($v) => trim(preg_replace('/\s+/u', ' ', (string) $v));
        $fields = [];
        foreach (['name', 'tag_line', 'description', 'show_times', 'remote_description'] as $key) {
            if (array_key_exists($key, $validated)) {
                $fields[$key] = [$event->{$key}, $validated[$key]];
            }
        }
        if (is_array($validated['location'] ?? null) && array_key_exists('hiddenLocation', $validated['location'])) {
            $fields['location.hiddenLocation'] = [$event->location?->hiddenLocation, $validated['location']['hiddenLocation']];
        }

        return collect($fields)
            ->filter(fn ($pair) => $plain($pair[0]) !== '' && ! str_contains($plain($pair[1]), $plain($pair[0])))
            ->map(fn ($pair) => (string) $pair[0])
            ->all();
    }

    /**
     * Current vs proposed values for a live-edit confirmation, so the AI can
     * show the user a concrete diff before anything is applied.
     */
    protected function changePreview(Event $event, array $validated): array
    {
        $event->loadMissing(['location', 'shows', 'tickets', 'genres', 'contentAdvisories', 'mobilityAdvisories', 'advisories', 'contactLevels', 'interactive_level', 'age_limits', 'remotelocations', 'videos']);

        $current = fn (string $key) => match ($key) {
            'location' => $event->location?->only(['kind', 'venue', 'venue_id', 'home', 'street', 'city', 'region', 'country', 'postal_code', 'latitude', 'longitude', 'hiddenLocationToggle', 'hiddenLocation']),
            'showtype' => $event->showtype,
            // Days older than a year live in the compact show history, not
            // the rows; name them so a diff never looks like they vanished.
            'dateArray' => $event->show_history
                ? ['rows' => $event->shows->pluck('date'), 'older_days' => GetEvent::historySummary($event)]
                : $event->shows->pluck('date'),
            'ongoing_config', 'always_config' => $event->showtype_config,
            'tickets' => $event->shows->isEmpty() ? [] : $event->currentTickets()->map->only(['name', 'ticket_price', 'currency', 'description'])->values(),
            'genres' => $event->genres->pluck('name'),
            'contentAdvisories' => $event->contentAdvisories->pluck('name'),
            'mobilityAdvisories' => $event->mobilityAdvisories->pluck('name'),
            'advisories' => $event->advisories?->only(['sexual', 'sexualDescription', 'audience']),
            'wheelchairReady' => $event->advisories ? $event->advisories->wheelchairLevel() === Advisory::WHEELCHAIR_FULL : null,
            'wheelchairAccess' => $event->advisories?->wheelchairLevel(),
            'wheelchairDescription' => $event->advisories?->wheelchairDescription,
            'contactLevel' => $event->contactLevels->first()?->only(['id', 'name']),
            'interactiveLevel' => $event->interactive_level?->only(['id', 'name']),
            'ageLimit' => $event->age_limits?->only(['id', 'name']),
            'remotelocations' => $event->remotelocations->pluck('name'),
            'videos' => $event->videos->map->only(['platform', 'url', 'rank']),
            default => $event->{$key} ?? null,
        };

        return collect($validated)->mapWithKeys(fn ($proposed, $key) => [
            $key => ['current' => $current($key), 'proposed' => $key === 'dateArray' && $this->dateArrayPreview !== null ? $this->dateArrayPreview : $proposed],
        ])->all();
    }

    /**
     * @return array<string, \Illuminate\JsonSchema\Types\Type>
     */
    /** @return array<string, mixed>|Response the request, or why it was refused */
    private function askToJoin(Event $event, array $join, User $user): array|Response
    {
        // A moderator may still file a listing in review under a show (a tour
        // submitted stop by stop); it already says what it says, so nothing is filled.
        $inReview = $event->status === Event::STATUS_IN_REVIEW && $user->isModerator();

        if (! $inReview && in_array($event->status, [Event::STATUS_IN_REVIEW, ...Event::LIVE_STATUSES], true)) {
            return Response::error('Only a draft asks to join a show from here. The other fields were saved. A moderator can link a live listing.');
        }

        // One answer for nothing there and for something hidden.
        $unavailable = RequestLink::UNAVAILABLE.' The other fields were saved. Show ids come from list-projects.';

        $target = isset($join['project_id']) ? Project::find($join['project_id']) : Event::find($join['source_event_id']);

        if ($target === null) {
            return Response::error($unavailable);
        }

        try {
            $request = app(RequestLink::class)->handle($event, $target, $user);
            $filled = $inReview ? [] : app(PrefillFromShow::class)->handle($event, $target, $user);
        } catch (ValidationException $e) {
            $reason = collect($e->errors())->flatten()->first();

            return Response::error($reason === RequestLink::UNAVAILABLE ? $unavailable : $reason);
        }

        return ['link_request_id' => $request->id, 'filled' => $filled];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'event_slug' => $schema->string()->description('The event slug from create-event-draft or list-my-events.')->required(),
            'name' => $schema->string()->description('Event name, max 100 chars. Required before submission.'),
            'tag_line' => $schema->string()->description('Short tagline shown under the name, max 250 chars. Required before submission.'),
            'description' => $schema->string()->description('Full plain-text description, max 5000 chars. Required before submission.'),
            'attendance_type_id' => $schema->integer()->description('1 = In Person, 2 = Remote/online. Ask this FIRST — it decides whether the event needs a location or remote platforms, and which categories are valid.'),
            'category_id' => $schema->integer()->description('Category id from list-event-attributes (pass attendance_type_id there to see only compatible categories; an incompatible category gets dissociated).'),
            'genres' => $schema->array()->description('1-10 genre objects, at least 1 required before submission: [{"id": 1, "name": "Horror"}]. Ids from list-event-attributes; a new name without an id creates a user genre — prefer existing ones.'),
            'special_thanks' => $schema->string()->description('Names to thank, one per line. Kept on the listing; not shown publicly yet.'),
            'project_id' => $schema->integer()->description('Your own draft only (moderators: also one in review): ask to join this show (from list-projects). Fills empty fields of a draft from the show and your earlier run.'),
            'source_event_id' => $schema->integer()->description('Your own draft only (moderators: also one in review): ask to join this standalone listing, which becomes a show when approved. The listing joined can be a draft or in review too, like the first stop of a tour: the link happens once both are approved.'),
            'location' => $schema->object()->description('First ask the user: is it AT A VENUE (a theatre, bar, hotel, gallery: a named space with its own page) or SOMEWHERE ELSE (a park, the streets, a home, a hidden location)? Say which in kind: "venue" or "place". At a venue: send venue_id (from search-venues; if it is not there, propose-venue) with kind "venue"; its address is copied and the address fields here are ignored. Somewhere else: send the address fields with kind "place" and no venue_id; venue is then just a label for the place, never a venue. Leave kind out only when the user has not said. A new address without venue_id takes the venue off. A hidden location is always "place" and never has a venue. For in-person events: {kind ("venue" or "place"), venue (display name, max 80 chars: longer is rejected), home (street number), street, city, region, region_long, country, country_long, postal_code, latitude, longitude, hiddenLocationToggle (bool), hiddenLocation}. Use geocode-address to resolve the exact fields from a human address and confirm the match with the user. If the location is a secret (hiddenLocationToggle=true), hiddenLocation must explain how attendees learn the address.'),
            'remotelocations' => $schema->array()->description('For remote events, 1-10 platforms, at least 1 required before submission: [{"name": "Zoom"}].'),
            'remote_description' => $schema->string()->description('For remote events: how attendees join, max 3000 chars.'),
            'timezone' => $schema->string()->description('IANA timezone of the event, e.g. "America/New_York". geocode-address results include coordinates you can infer it from.'),
            'showtype' => $schema->string()->enum(['s', 'o', 'a'])->description('s = specific dates, o = ongoing/recurring, a = always available. WARNING: changing this wipes and recreates all shows (ticket tiers are kept). Always-available events have no embargo on the website, so clear it explicitly with embargo_date=null when switching to "a".'),
            'dateArray' => $schema->array()->description('The calendar dates the event plays, each as a plain date "Y-m-d" ("2026-10-31" = Oct 31 in the event timezone). Do not send times of day here; they belong in show_times. (Older form: a "Y-m-d H:i:s" value is a real UTC instant and lands on whatever local day that is. A value at exactly 00:00:00 is accepted only where that is also its local day, as in timezones at or ahead of UTC; elsewhere, such as the Americas, it is refused as ambiguous_dates, so send plain dates. get-event\'s show_days are already plain dates: copy those, not show_dates.) One show is stored per calendar day. REQUIRED for showtype=s (list every specific date). OPTIONAL for showtype=o: send ongoing_config instead and the server expands the weekly recurrence for you. Only include dateArray for an ongoing event when you need exceptions (e.g. skip a holiday week) — and then send the FULL list of occurrence dates you want, because an explicit dateArray REPLACES the whole schedule rather than subtracting from it. The one exception is the older show days get-event reports under older_show_days (days more than a year old, kept as weekly runs): they are kept automatically, so do not list them. To drop some, name them in remove_older_show_days.'),
            'ongoing_config' => $schema->object()->description('For showtype=o: {startDate, endDate (plain dates "Y-m-d" in the event timezone, e.g. "2026-11-06"; a UTC "Y-m-d H:i:s" anchored at noon in the event timezone also works, and an exact midnight means that date), daysOfWeek: [0-6, Sunday=0]}. The server generates the concrete occurrence dates from this rule — send it alone, WITHOUT dateArray, for a normal weekly run. For a NEW run, startDate is the day it really began, however long ago (staff can go back up to '.Show::STAFF_LOOKBACK_YEARS.' years; days more than a year old are kept compactly). For a run that already has older_show_days (see get-event), start the recipe at the earliest day in show_days: the older days are kept as they are, and a recipe reaching further back does not add days to them.'),
            'always_config' => $schema->object()->description('For showtype=a: {endDate: a plain date "Y-m-d" in the event timezone (or a UTC "Y-m-d H:i:s"; an exact midnight means that date)} — the day the listing should close. Defaults to 6 months out if omitted.'),
            'show_times' => $schema->string()->description('Human-readable showtimes text, max 500 chars, e.g. "Fridays 8pm, Saturdays 6pm & 9pm".'),
            'tickets' => $schema->array()->description('1-'.EventUpdateRules::MAX_TICKET_TIERS.' ticket tiers for the event: [{"name": "General", "ticket_price": 25.00, "currency": "USD", "description": ""}]. Names must be unique; name "Free" requires price 0; name "PWYC" = pay-what-you-can; description shows truncated around 60 chars. Currency is a 3-letter ISO 4217 code (USD, GBP, EUR, AUD, SGD, JPY, INR…) — any current currency is accepted; omit it and the event\'s location country decides (USD for remote events). Requires dates to exist first.'),
            'ticketUrl' => $schema->string()->description('URL where attendees buy tickets. Required before submission.'),
            'websiteUrl' => $schema->string()->description('Event or organizer website URL.'),
            'call_to_action' => $schema->string()->description('Ticket-button text, keep to 20 chars. Required before submission — default to "Get Tickets" if the user has no preference.'),
            'contactLevel' => $schema->object()->description('{id} from list-event-attributes contact_levels (name optional): how much performers physically contact the audience. Required before submission.'),
            'interactiveLevel' => $schema->object()->description('{id} from list-event-attributes interactive_levels (name/description optional): how much the audience participates. Required before submission.'),
            'ageLimit' => $schema->object()->description('{id} from list-event-attributes age_limits. Required before submission.'),
            'advisories' => $schema->object()->description('{sexual: bool, sexualDescription, audience}. ALWAYS ask the user whether the event contains sexual content — an explicit yes/no is required before submission, and if yes, sexualDescription (max 1000) must explain it. "audience" (max 1000) describes the role the audience plays and is also required. Answering the sexual question automatically adds the matching "Sexual Content"/"No Sexual Content" chip to the content advisories.'),
            'contentAdvisories' => $schema->array()->description('Content warnings: [{"name": "Loud noises"}]. At least 1 beyond the automatic sexual-content chip is required before submission, max 16 total. Offer the user the options from list-event-attributes first; free-form names are allowed but prefer existing ones.'),
            'mobilityAdvisories' => $schema->array()->description('Mobility/accessibility notes: [{"name": "Extended standing"}]. At least 1 beyond the automatic wheelchair chip is required before submission, max 16 total. Offer options from list-event-attributes first.'),
            'wheelchairAccess' => $schema->string()->enum(Advisory::WHEELCHAIR_LEVELS)->description('ALWAYS ask the user how wheelchair accessible the event is: "full" (fully accessible), "partial" (some areas or activities are not) or "none" (not accessible). An explicit answer is required before submission. Answering automatically adds the matching "Wheelchair Accessible"/"Partially Wheelchair Accessible"/"Not Wheelchair Accessible" mobility chip.'),
            'wheelchairDescription' => $schema->string()->description('Required (max 1000) when wheelchairAccess is "partial" or "none": ask the user to explain what is and is not accessible. Cleared when the answer is "full".'),
            'embargo_date' => $schema->string()->description('Optional "Y-m-d H:i:s" as a wall-clock time in the EVENT\'S OWN timezone (not UTC), in the future: if set, the event stays hidden until then after approval. The website stores the chosen day and time (noon unless one is picked), e.g. "2026-10-01 08:00:00"; the publisher runs every five minutes. Send null to lift an embargo and publish immediately. Omitting it leaves any existing embargo untouched.'),
            'videos' => $schema->array()->description('Optional, up to 4: [{"platform": "youtube"|"tiktok", "url": "...", "id": "platform video id", "rank": 0}]. Instagram is not supported.'),
            'acknowledge_duplicate' => $schema->boolean()->description('Set true only after the user confirms a duplicate-name warning.'),
            'replace_starter_text' => $schema->boolean()->description('Required to replace (not add to) the text already in an unfinished draft someone outside the organizer\'s team started (staff only): the first call returns their current text instead of applying. Show it to the user, get their explicit OK, then retry with this set to true.'),
            'confirm_live_edit' => $schema->boolean()->description('Required when editing a PUBLISHED or EMBARGOED event: the first call returns a current-vs-proposed diff instead of applying. Show the user the diff, get their explicit confirmation, then retry with this set to true.'),
            'remove_older_show_days' => $schema->array()->description('Older show days to delete, as calendar dates "Y-m-d" (days listed under older_show_days in get-event). Those days are otherwise always kept when you send dateArray or ongoing_config. Deleting a day that already happened is staff-only; for anyone else it is kept and reported under preserved_past_dates.'),
            'replace_older_show_days' => $schema->boolean()->description('Rarely needed. true makes dateArray (or the ongoing_config expansion) the WHOLE schedule, older show days included, so any older day it leaves out is deleted (staff only). Default false: older show days are kept.'),
            'confirm_schedule_replace' => $schema->boolean()->description('Required when a schedule change would DELETE existing shows (a showtype switch, or a dateArray that drops dates): the first call returns action_required=confirm_schedule_replace with the count. Shows are hard-deleted with no undo — tell the user how many will be removed, get their explicit confirmation, then retry with this set to true.'),
        ];
    }
}
