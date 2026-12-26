<?php

namespace App\Console\Commands;

use App\Models\EventPage;
use App\Support\Line;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Measures how many bookings a minute this server takes, against a throwaway event only. It removes what it
 * booked. It runs on the server itself, so it shares the machine and the answer errs on the safe side.
 */
class EventLoadTest extends Command
{
    protected $signature = 'rezlify:load-test {slug : A free event with "Load test" in its name} {--seconds=20 : How long each step runs} {--url= : The API address, if APP_URL is not it}';

    protected $description = 'Find how many event bookings a minute this server handles';

    private int $phone = 0;

    public function handle(): int
    {
        $event = EventPage::query()->with('tickets')->where('slug', $this->argument('slug'))->first();
        $problem = match (true) {
            $event === null => 'There is no event with that link name.',
            ! Str::contains(Str::lower($event->title), 'load test') => 'Only an event with "Load test" in its name can be tested, so a real one is never touched.',
            $event->kind !== 'event' || $event->status !== 'open' || $event->closedReason() !== null => 'The test event has to be open and still to come.',
            $event->tickets->contains(fn ($t) => $t->price_naira > 0) => 'Every ticket on the test event has to be free.',
            (bool) $event->send_email => 'Turn off "Email the ticket to guests" on the test event.',
            ! empty($event->questions) => 'Remove the extra questions from the test event.',
            (string) config('services.proxy.key') === '' => 'API_PROXY_KEY is not set in .env, so every visitor would count as one. Set it here and on Vercel first.',
            default => null,
        };
        if ($problem) {
            $this->error($problem);

            return self::FAILURE;
        }

        $base = rtrim((string) ($this->option('url') ?: rtrim((string) config('app.url'), '/').'/api'), '/');
        $first = rescue(fn () => Http::acceptJson()->timeout(15)->get("{$base}/events/{$event->slug}"), null, false);
        if (! $first?->successful()) {
            $this->error("Could not open {$base}/events/{$event->slug}. Give the API address with --url=https://.../api");

            return self::FAILURE;
        }

        $this->line("Testing {$base} with \"{$event->title}\". Do this when nobody is buying.");
        $seconds = max(1, min(120, (int) $this->option('seconds')));
        $ticket = $event->tickets->first()?->id;
        $this->phone = random_int(0, 9_000_000);
        $best = 0;

        try {
            foreach ([5, 10, 20, 40] as $together) {
                $step = $this->step($base, $event->slug, $ticket, $together, $seconds);
                $this->line(sprintf('%2d at once: %5d bookings a minute, usually %.1fs each round, %d of %d failed%s', $together, $step['per_minute'], $step['usual'], $step['failed'], $step['tried'], $step['why']));
                if ($step['failed'] > $step['tried'] * 0.02 || $step['usual'] > 3) {
                    break;
                }
                $best = max($best, $step['per_minute']);
            }
        } finally {
            $this->clean($event);
        }

        if ($best === 0) {
            $this->error('The server struggled even with 5 at once. Send this whole output before changing anything.');

            return self::FAILURE;
        }
        $suggest = max(30, (int) (floor($best * 0.6 / 10) * 10));
        $this->info("Best healthy rate: {$best} bookings a minute. Set the waiting line in admin to {$suggest}.");

        return self::SUCCESS;
    }

    /** Rounds of visitors: each opens the page, then books. */
    private function step(string $base, string $slug, ?int $ticket, int $together, int $seconds): array
    {
        $started = microtime(true);
        $booked = 0;
        $tried = 0;
        $failed = 0;
        $rounds = [];
        $codes = [];

        do {
            $round = microtime(true);
            $replies = Http::pool(fn (Pool $pool) => array_map(fn () => $pool->withHeaders($this->visitor())->acceptJson()->timeout(20)->get("{$base}/events/{$slug}"), range(1, $together)));
            $bookings = Http::pool(fn (Pool $pool) => array_map(function () use ($pool, $base, $slug, $ticket) {
                $n = ++$this->phone;

                return $pool->withHeaders($this->visitor())->acceptJson()->timeout(20)->post("{$base}/events/{$slug}/register", [
                    'ticket_id' => $ticket, 'name' => "Load test {$n}", 'phone' => sprintf('0803%07d', $n % 10_000_000),
                    // A turn made here, so the test measures the server without moving the real line.
                    'turn' => Line::turn($slug),
                ]);
            }, range(1, $together)));
            $rounds[] = microtime(true) - $round;

            foreach ([...array_values($replies), ...array_values($bookings)] as $reply) {
                $tried++;
                if (! $reply instanceof Response || ! $reply->successful()) {
                    $failed++;
                    $code = $reply instanceof Response ? $reply->status() : 'no answer';
                    $codes[$code] = ($codes[$code] ?? 0) + 1;
                }
            }
            $booked += count(array_filter($bookings, fn ($r) => $r instanceof Response && $r->successful()));
        } while (microtime(true) - $started < $seconds);

        sort($rounds);

        return [
            'per_minute' => (int) round($booked / (microtime(true) - $started) * 60),
            'usual' => $rounds[intdiv(count($rounds), 2)],
            'tried' => $tried,
            'failed' => $failed,
            'why' => $codes ? ' ('.collect($codes)->map(fn ($n, $code) => "{$code}: {$n}")->implode(', ').')' : '',
        ];
    }

    private function visitor(): array
    {
        return ['X-Proxy-Key' => (string) config('services.proxy.key'), 'X-Client-IP' => '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254)];
    }

    private function clean(EventPage $event): void
    {
        $removed = $event->registrations()->where('name', 'like', 'Load test %')->delete();
        $live = $event->registrations()->whereNull('cancelled_at');
        $event->forceFill(['registrations_count' => (clone $live)->count()])->save();
        foreach ($event->tickets as $ticket) {
            $ticket->forceFill(['registrations_count' => (clone $live)->where('event_ticket_type_id', $ticket->id)->count()])->save();
        }
        $this->line("Removed {$removed} test bookings.");
    }
}
