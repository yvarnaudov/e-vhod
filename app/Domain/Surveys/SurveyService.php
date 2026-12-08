<?php

namespace App\Domain\Surveys;

use App\Enums\MembershipStatus;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyParticipation;
use App\Models\SurveyQuestion;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\SurveyNotification;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Surveys of the owners of one building: who may answer (a unit with an owner, one answer per unit), taking the answers (final, and in an
 * anonymous survey with no link left between a unit and what it said), the result, and telling the owners (when it opens, and a reminder
 * to those who have not answered before it closes).
 */
class SurveyService
{
    /** Owners who have not answered are reminded this long before the survey closes. */
    public const REMIND_BEFORE_DAYS = 2;

    public function __construct(private CurrentTenant $current) {}

    /** The units that may answer: those of the building that have an owner now. @return Builder<Unit> */
    public function eligibleUnits(Survey $survey): Builder
    {
        return Unit::where('building_id', $survey->building_id)->whereHas('ownerships', fn ($o) => $o
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today())));
    }

    /** @return array{units: int, answered: int, pending: Collection<int, Unit>, answered_units: Collection<int, Unit>} */
    public function participation(Survey $survey): array
    {
        $done = $survey->participations()->pluck('unit_id');
        $units = $this->eligibleUnits($survey)->with(['type:id,name', 'entrance:id,name'])->get()
            ->sortBy(fn (Unit $u) => str_pad($u->number, 6, '0', STR_PAD_LEFT))->values();

        // A unit that lost its owner after it had answered still counts as having answered.
        $answered = Unit::whereIn('id', $done)->with(['type:id,name', 'entrance:id,name'])->get()->sortBy(fn (Unit $u) => str_pad($u->number, 6, '0', STR_PAD_LEFT))->values();

        return [
            'units' => $units->pluck('id')->merge($done)->unique()->count(),
            'answered' => $done->count(),
            'pending' => $units->reject(fn (Unit $u) => $done->contains($u->id))->values(),
            'answered_units' => $answered,
        ];
    }

    /**
     * Puts the draft to the owners: from now on it can be answered. It needs at least one question, and a closing time (if any) still ahead.
     *
     * @throws ValidationException
     */
    public function publish(Survey $survey): void
    {
        if (! $survey->isDraft()) {
            return;
        }
        if (! $survey->questions()->exists()) {
            throw ValidationException::withMessages(['survey' => __('surveys.errors.no_questions')]);
        }
        if ($survey->closes_at !== null && $survey->closes_at->isPast()) {
            throw ValidationException::withMessages(['closes_at' => __('surveys.errors.closes_in_past')]);
        }

        $survey->update(['status' => Survey::OPEN, 'published_at' => now()]);
        $this->notify($survey, SurveyNotification::OPENED);
    }

    public function close(Survey $survey): void
    {
        if ($survey->status === Survey::OPEN) {
            $survey->update(['status' => Survey::CLOSED, 'closed_at' => now()]);
        }
    }

    /**
     * An owner answers for some of their units at once: the same answers are recorded for each unit that has not answered yet.
     *
     * @param  list<string>  $unitIds  units the user owns (checked by the caller)
     * @param  array<string, mixed>  $input  question id => option id | list of option ids | text
     * @return int how many units were recorded
     *
     * @throws ValidationException
     */
    public function submit(Survey $survey, User $user, array $unitIds, array $input): int
    {
        abort_unless($survey->isOpen(), 422);

        $answers = $this->clean($survey, $input);
        $done = $survey->participations()->whereIn('unit_id', $unitIds)->pluck('unit_id')->all();
        $todo = array_values(array_diff($unitIds, $done));

        if ($todo === []) {
            throw ValidationException::withMessages(['unit_ids' => __('surveys.errors.already_answered')]);
        }

        DB::transaction(function () use ($survey, $user, $todo, $answers) {
            foreach ($todo as $unitId) {
                // Unique per survey and unit: a second answer for the same unit (two owners at once) cannot get in.
                SurveyParticipation::create([
                    'survey_id' => $survey->id, 'unit_id' => $unitId, 'user_id' => $survey->anonymous ? null : $user->getKey(), 'submitted_at' => now(),
                ]);
                SurveyAnswer::create(['survey_id' => $survey->id, 'unit_id' => $survey->anonymous ? null : $unitId, 'answers' => $answers]);
            }
        });

        return count($todo);
    }

    /**
     * What was answered, checked against the questions: an option must be one of the question's, a required question must be answered.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string|list<string>>
     */
    public function clean(Survey $survey, array $input): array
    {
        $out = [];
        $errors = [];

        foreach ($survey->questions as $q) {
            $value = $input[$q->id] ?? null;
            $key = "answers.{$q->id}";

            if ($q->type === SurveyQuestion::TEXT) {
                $text = is_string($value) ? trim($value) : '';
                if ($text === '') {
                    $q->required && $errors[$key] = __('surveys.errors.required');

                    continue;
                }
                if (mb_strlen($text) > 2000) {
                    $errors[$key] = __('surveys.errors.too_long');

                    continue;
                }
                $out[$q->id] = $text;

                continue;
            }

            $picked = collect(is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]))->filter(fn ($v) => is_string($v))->unique()->values();

            if ($picked->isEmpty()) {
                $q->required && $errors[$key] = __('surveys.errors.required');

                continue;
            }
            if ($picked->diff($q->optionIds())->isNotEmpty() || ($q->type === SurveyQuestion::SINGLE && $picked->count() > 1)) {
                $errors[$key] = __('surveys.errors.bad_option');

                continue;
            }

            $out[$q->id] = $q->type === SurveyQuestion::SINGLE ? $picked->first() : $picked->all();
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    /**
     * The result per question: how many chose each option (and what share of those who answered it), and — for staff — the free texts.
     *
     * @return list<array<string, mixed>>
     */
    public function results(Survey $survey, bool $withTexts): array
    {
        $rows = $survey->answers()->pluck('answers');

        return $survey->questions->map(function (SurveyQuestion $q) use ($rows, $withTexts) {
            $given = $rows->map(fn ($a) => $a[$q->id] ?? null)->filter(fn ($v) => $v !== null && $v !== []);
            $base = ['id' => $q->id, 'text' => $q->text, 'type' => $q->type, 'answered' => $given->count()];

            if ($q->type === SurveyQuestion::TEXT) {
                return $base + ['texts' => $withTexts ? $given->values()->all() : null];
            }

            $counts = array_count_values($given->flatMap(fn ($v) => (array) $v)->all());

            return $base + ['options' => collect($q->options)->map(fn ($o) => [
                'id' => $o['id'], 'label' => $o['label'], 'count' => (int) ($counts[$o['id']] ?? 0),
                'percent' => $given->count() ? round(($counts[$o['id']] ?? 0) / $given->count() * 100, 1) : 0.0,
            ])->values()->all()];
        })->values()->all();
    }

    /** Named survey: what each unit answered, for the manager. @return list<array{unit: string, answers: array<string, mixed>}> */
    public function byUnit(Survey $survey): array
    {
        if ($survey->anonymous) {
            return [];
        }

        return $survey->answers()->with(['unit.type:id,name', 'unit.entrance:id,name'])->get()
            ->filter(fn (SurveyAnswer $a) => $a->unit !== null)
            ->sortBy(fn (SurveyAnswer $a) => str_pad($a->unit->number, 6, '0', STR_PAD_LEFT))
            ->map(fn (SurveyAnswer $a) => ['unit' => $a->unit->label(), 'answers' => $a->answers])->values()->all();
    }

    /** Whether this owner may see the result now. */
    public function resultsVisibleToOwners(Survey $survey, bool $answered): bool
    {
        return match ($survey->show_results) {
            Survey::RESULTS_ALWAYS => $survey->isClosed() || $answered,
            Survey::RESULTS_AFTER_CLOSE => $survey->isClosed(),
            default => false,
        };
    }

    /** Accounts of the owners of the building's units, all of them or only those whose unit has not answered. @return Collection<int, User> */
    public function ownerUsers(Survey $survey, bool $onlyPending): Collection
    {
        $units = $this->eligibleUnits($survey);

        if ($onlyPending) {
            $units->whereNotIn('id', $survey->participations()->select('unit_id'));
        }

        $userIds = $units->with(['ownerships' => fn ($o) => $o
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()))->with('person:id,user_id')])
            ->get()->flatMap(fn (Unit $u) => $u->ownerships->map(fn ($o) => $o->person?->user_id))->filter()->unique();

        return User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $userIds)->select('user_id'))->get();
    }

    /** Tells the owners (bell, and mail or phone as each chose): that it opened, or — to those who have not answered — that it is about to close. */
    public function notify(Survey $survey, string $kind): int
    {
        $survey->loadMissing('building');
        $users = $this->ownerUsers($survey, $kind === SurveyNotification::REMINDER);
        $notification = new SurveyNotification($survey, $kind);

        foreach ($users as $user) {
            SafeMail::user($user, $notification);
        }

        $survey->update($kind === SurveyNotification::REMINDER ? ['reminded_at' => now()] : ['notified_at' => now()]);

        return $users->count();
    }

    /** The hourly work: close what has run out, remind those who have not answered, and tell about a survey that opened without a word. */
    public function sendDue(): int
    {
        $sent = 0;

        foreach (Survey::where('status', Survey::OPEN)->whereNotNull('closes_at')->where('closes_at', '<=', now())->get() as $survey) {
            $survey->update(['status' => Survey::CLOSED, 'closed_at' => $survey->closes_at]);
        }

        foreach (Survey::where('status', Survey::OPEN)->whereNull('notified_at')->get() as $survey) {
            $sent += $this->notify($survey, SurveyNotification::OPENED);
        }

        $remind = Survey::where('status', Survey::OPEN)->whereNull('reminded_at')->whereNotNull('closes_at')
            ->where('closes_at', '<=', now()->addDays(self::REMIND_BEFORE_DAYS))->get();
        foreach ($remind as $survey) {
            // Opened less than the reminder time before its end: everybody was told a moment ago, nobody needs the same words again.
            $survey->published_at?->gt($survey->closes_at->subDays(self::REMIND_BEFORE_DAYS)) ? $survey->update(['reminded_at' => now()]) : $sent += $this->notify($survey, SurveyNotification::REMINDER);
        }

        return $sent;
    }

    /** @return list<array{id: string, label: string}> */
    public static function options(array $labels): array
    {
        return collect($labels)->map(fn ($l) => trim((string) $l))->filter()->map(fn ($l) => ['id' => (string) Str::uuid(), 'label' => $l])->values()->all();
    }
}
