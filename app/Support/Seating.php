<?php

namespace App\Support;

use App\Models\EventOrder;
use App\Models\EventRegistration;
use App\Models\EventTicketType;
use Illuminate\Validation\ValidationException;

/**
 * Seat and table numbers. A seat is a place in a ticket type's plan, counted from 0, and the database allows
 * each one only once. Call give() inside the transaction that makes the tickets, with the page locked.
 */
class Seating
{
    public const MOST = 100_000;

    /** The organiser's plan, tidied. Null when seats aren't numbered. */
    public static function plan(?string $mode, ?array $given, string $name): ?array
    {
        $number = function (string $key, int $most, string $what) use ($given, $name): int {
            $value = (int) ($given[$key] ?? 0);
            if ($value < 1 || $value > $most) {
                self::fail("“{$name}”: {$what} must be from 1 to ".number_format($most).'.');
            }

            return $value;
        };

        if ($mode === 'seats') {
            $plan = [
                'section' => trim((string) ($given['section'] ?? '')),
                'rows' => $number('rows', 500, 'the number of rows'),
                'per_row' => $number('per_row', 500, 'seats in a row'),
            ];
        } elseif ($mode === 'tables') {
            $plan = [
                'tables' => $number('tables', 5000, 'the number of tables'),
                'per_table' => $number('per_table', 50, 'seats at a table'),
                'first' => max(1, min(100_000, (int) ($given['first'] ?? 1))),
                'whole' => (bool) ($given['whole'] ?? false),
            ];
            if ($plan['whole'] && $plan['per_table'] < 2) {
                self::fail("“{$name}”: a whole table needs at least 2 seats.");
            }
        } else {
            return null;
        }

        if (self::capacity($mode, $plan) > self::MOST) {
            self::fail("“{$name}”: that is more than ".number_format(self::MOST).' seats.');
        }

        return $plan;
    }

    public static function capacity(string $mode, array $plan): int
    {
        return $mode === 'seats' ? $plan['rows'] * $plan['per_row'] : $plan['tables'] * $plan['per_table'];
    }

    /** What is printed on the ticket, such as "Section A · Row 3 · Seat 12" or "Table 5 · Seat 2". */
    public static function label(string $mode, array $plan, int $place): string
    {
        $unit = $mode === 'seats' ? $plan['per_row'] : $plan['per_table'];
        $group = intdiv($place, $unit);
        $seat = $place % $unit + 1;

        if ($mode === 'tables') {
            return 'Table '.($plan['first'] + $group).' · Seat '.$seat;
        }

        return ($plan['section'] !== '' ? "Section {$plan['section']} · " : '').'Row '.($group + 1).' · Seat '.$seat;
    }

    /** Once tickets are out, numbers already given must keep meaning the same seat. */
    public static function keepsNumbers(EventTicketType $ticket, ?string $mode, ?array $plan): void
    {
        $spoken = $ticket->registrations_count + EventOrder::held($ticket->event_page_id, $ticket->id);
        if ($spoken === 0) {
            return;
        }
        $sorry = "People already hold or are buying “{$ticket->name}” tickets, so";
        if ($mode !== $ticket->seating) {
            self::fail("{$sorry} its seating can’t be changed. Add a new ticket type instead.");
        }
        if ($mode === null) {
            return;
        }
        $fixed = $mode === 'seats' ? ['section', 'per_row'] : ['per_table', 'first', 'whole'];
        foreach ($fixed as $key) {
            if (($ticket->seat_plan[$key] ?? null) !== $plan[$key]) {
                self::fail("{$sorry} only the number of ".($mode === 'seats' ? 'rows' : 'tables').' can be changed.');
            }
        }
        $highest = EventRegistration::query()->where('event_ticket_type_id', $ticket->id)->max('seat_no');
        if (self::capacity($mode, $plan) < max($spoken, $highest === null ? 0 : (int) $highest + 1)) {
            self::fail("{$sorry} you can’t have fewer ".($mode === 'seats' ? 'rows' : 'tables').' than are already in use.');
        }
    }

    /** The other seats at a table bought whole. Seats the buyer didn't name are shown as their guests. */
    public static function guests(string $buyer, int $seats, array $names = []): array
    {
        $buyer = mb_substr(trim($buyer), 0, 60);

        return array_map(function (int $n) use ($buyer, $names) {
            $name = trim((string) ($names[$n - 2] ?? ''));

            return ['name' => mb_strlen($name) >= 2 ? $name : "Guest {$n} of {$buyer}", 'email' => null, 'phone' => null, 'answers' => []];
        }, range(2, $seats));
    }

    /** Numbers everyone in one booking: side by side in a row or at a table when there is room. */
    public static function give(EventTicketType $ticket, EventRegistration $booker): void
    {
        if (! $ticket->seating) {
            return;
        }
        $mode = $ticket->seating;
        $plan = $ticket->seat_plan;
        $people = EventRegistration::query()->where(fn ($q) => $q->where('id', $booker->id)->orWhere('booked_with', $booker->id))->orderBy('id')->get();
        $taken = array_flip(EventRegistration::query()->where('event_ticket_type_id', $ticket->id)->whereNotNull('seat_no')->pluck('seat_no')->map(fn ($n) => (int) $n)->all());
        $places = self::pick(self::capacity($mode, $plan), $mode === 'seats' ? $plan['per_row'] : $plan['per_table'], $taken, $people->count());

        foreach ($people->values() as $i => $person) {
            if (isset($places[$i])) {
                $person->forceFill(['seat_no' => $places[$i], 'seat_label' => self::label($mode, $plan, $places[$i])])->save();
            }
        }
        $booker->refresh();
    }

    /** @return list<int> */
    public static function pick(int $total, int $unit, array $taken, int $wanted): array
    {
        $free = fn (int $from, int $to) => array_values(array_filter(range($from, $to), fn (int $n) => ! isset($taken[$n])));

        // Next to each other.
        $run = [];
        for ($n = 0; $n < $total; $n++) {
            if ($n % $unit === 0) {
                $run = [];
            }
            $run = isset($taken[$n]) ? [] : [...$run, $n];
            if (count($run) === $wanted) {
                return $run;
            }
        }
        // The same row or table.
        for ($from = 0; $from < $total; $from += $unit) {
            $here = $free($from, min($total, $from + $unit) - 1);
            if (count($here) >= $wanted) {
                return array_slice($here, 0, $wanted);
            }
        }

        // Wherever there is room.
        return $total > 0 ? array_slice($free(0, $total - 1), 0, $wanted) : [];
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['tickets' => $message]);
    }
}
