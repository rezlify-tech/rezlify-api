<?php

namespace App\Support;

use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The terms that go with a quote, so a quote becomes a simple contract once the customer pays:
 *   scope         what the work covers
 *   deliverables  what the customer gets at the end (up to 10)
 *   due_on        the date it will be finished by
 *   revisions     how many rounds of changes are included
 *   excluded      anything not included, or what the customer must provide
 *
 * Professionals must add terms to every quote. Artisans may (e.g. a tailor's delivery date).
 */
class BookingTerms
{
    public const MAX_DELIVERABLES = 10;

    public const MAX_REVISIONS = 10;

    /** Longest a job can be quoted for. */
    public const MAX_DAYS = 365;

    public static function required(Booking $booking): bool
    {
        return (Trades::find($booking->trade)['side'] ?? 'artisan') === 'professional';
    }

    /** Validation rules for the "terms" part of the quote form. */
    public static function rules(bool $required): array
    {
        $req = $required ? 'required' : 'nullable';

        return [
            'terms' => [$required ? 'required' : 'nullable', 'array'],
            'terms.scope' => [$req, 'string', 'min:10', 'max:1500'],
            'terms.deliverables' => [$req, 'array', 'min:1', 'max:'.self::MAX_DELIVERABLES],
            'terms.deliverables.*' => ['required', 'string', 'min:2', 'max:120'],
            'terms.due_on' => [$req, 'date_format:Y-m-d'],
            'terms.revisions' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_REVISIONS],
            'terms.excluded' => ['nullable', 'string', 'max:600'],
        ];
    }

    public static function messages(): array
    {
        return [
            'terms.required' => 'Add the terms: what the work covers, what you\'ll hand over and by when.',
            'terms.scope.required' => 'Say what the work covers.',
            'terms.scope.min' => 'Say a little more about what the work covers.',
            'terms.deliverables.required' => 'Add at least one thing you\'ll hand over, e.g. "Logo in PNG and SVG".',
            'terms.deliverables.max' => 'Add up to '.self::MAX_DELIVERABLES.' things you\'ll hand over.',
            'terms.deliverables.*.required' => 'Describe each thing you\'ll hand over.',
            'terms.due_on.required' => 'Choose the date it will be finished by.',
            'terms.due_on.date_format' => 'Choose a date.',
        ];
    }

    /**
     * Tidies the terms (null when nothing was given). The due date must be today or later,
     * and within a year.
     */
    public static function clean(?array $terms): ?array
    {
        if (! $terms) {
            return null;
        }

        $scope = trim((string) ($terms['scope'] ?? ''));
        $deliverables = array_values(array_filter(array_map(fn ($d) => trim((string) $d), $terms['deliverables'] ?? []), fn ($d) => $d !== ''));
        $due = isset($terms['due_on']) && $terms['due_on'] ? CarbonImmutable::createFromFormat('Y-m-d', $terms['due_on'], 'Africa/Lagos')->startOfDay() : null;
        $excluded = trim((string) ($terms['excluded'] ?? ''));
        $revisions = isset($terms['revisions']) && $terms['revisions'] !== '' && $terms['revisions'] !== null ? (int) $terms['revisions'] : null;

        if ($scope === '' && ! $deliverables && ! $due && $excluded === '' && $revisions === null) {
            return null;
        }

        if ($due) {
            $today = CarbonImmutable::now('Africa/Lagos')->startOfDay();
            if ($due->lt($today)) {
                throw ValidationException::withMessages(['terms.due_on' => 'Choose today or a later date.']);
            }
            if ($due->gt($today->addDays(self::MAX_DAYS))) {
                throw ValidationException::withMessages(['terms.due_on' => 'Choose a date within a year.']);
            }
        }

        return [
            'scope' => $scope !== '' ? $scope : null,
            'deliverables' => $deliverables,
            'due_on' => $due?->toDateString(),
            'revisions' => $revisions,
            'excluded' => $excluded !== '' ? $excluded : null,
        ];
    }

    /** For the website. */
    public static function present(Booking $b): ?array
    {
        $t = $b->terms;
        if (! $t) {
            return null;
        }
        $due = $b->due_on;
        $finished = in_array($b->status, [Booking::COMPLETED, Booking::REFUNDED], true) || $b->done_at !== null;

        return [
            'scope' => $t['scope'] ?? null,
            'deliverables' => array_values($t['deliverables'] ?? []),
            'dueOn' => $due?->toDateString(),
            'revisions' => $t['revisions'] ?? null,
            'excluded' => $t['excluded'] ?? null,
            'acceptedAt' => $b->terms_accepted_at?->toIso8601String(),
            // Paid, not handed over, and the date has passed.
            'overdue' => $due !== null && ! $finished && in_array($b->status, [Booking::PAID, Booking::DISPUTED], true)
                && $due->lt(now('Africa/Lagos')->startOfDay()),
        ];
    }
}
