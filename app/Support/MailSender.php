<?php

namespace App\Support;

use App\Models\MailCampaign;
use App\Models\MailRecipient;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Sends campaigns a few at a time. `php artisan mailing:run` runs every minute: it starts
 * campaigns that were scheduled, then sends one small batch, never going past the daily limit
 * (which leaves room for sign-in codes and receipts on the same email plan).
 */
class MailSender
{
    public const BATCH = 15;

    public const DEFAULT_DAILY_CAP = 60;

    public static function dailyCap(): int
    {
        return max(0, (int) Setting::get('mailing_daily_cap', self::DEFAULT_DAILY_CAP));
    }

    public static function sentToday(): int
    {
        $start = CarbonImmutable::now('Africa/Lagos')->startOfDay()->utc();

        return MailRecipient::query()->where('status', 'sent')->where('sent_at', '>=', $start)->count();
    }

    /** Works out who gets it, and puts them in the queue. Returns how many. */
    public function start(MailCampaign $c): int
    {
        $creator = $c->created_by ? User::find($c->created_by) : null;
        $now = now();

        return DB::transaction(function () use ($c, $creator, $now) {
            $c->recipients()->delete();
            $n = 0;
            MailAudience::query($c->audience, $creator)->select(['id', 'email', 'name'])->chunkById(200, function ($users) use ($c, &$n) {
                $rows = $users->map(fn ($u) => [
                    'campaign_id' => $c->id, 'user_id' => (string) $u->getKey(), 'email' => $u->email,
                    'name' => MailRenderer::firstName($u->name), 'status' => 'queued',
                ])->all();
                MailRecipient::query()->insert($rows);
                $n += count($rows);
            });

            if ($n === 0) {
                return 0;
            }
            $c->update(['status' => 'sending', 'started_at' => $now, 'finished_at' => null]);

            return $n;
        });
    }

    /** One pass of the every-minute job. Returns how many emails went out. */
    public function run(): int
    {
        foreach (MailCampaign::query()->where('status', 'scheduled')->where('send_at', '<=', now())->get() as $due) {
            if ($this->start($due) === 0) {
                $due->update(['status' => 'sent', 'started_at' => now(), 'finished_at' => now()]);
            }
        }

        $room = self::dailyCap() - self::sentToday();
        $sent = 0;
        $pause = (int) config('rezlify.mail.pause_ms', 600);

        foreach (MailCampaign::query()->where('status', 'sending')->orderBy('id')->get() as $c) {
            $take = min(self::BATCH - $sent, $room - $sent);
            if ($take > 0) {
                $queued = $c->recipients()->where('status', 'queued')->orderBy('id')->limit($take)->get();
                foreach ($queued as $r) {
                    $result = $this->deliver($c, $r);
                    if ($result === 'stop') {
                        return $sent;
                    }
                    $sent += $result === 'sent' ? 1 : 0;
                    if ($pause > 0) {
                        usleep($pause * 1000);
                    }
                }
            }
            if (! $c->recipients()->where('status', 'queued')->exists()) {
                $c->update(['status' => 'sent', 'finished_at' => now()]);
            }
        }

        return $sent;
    }

    /** @return 'sent'|'failed'|'skipped'|'stop' */
    private function deliver(MailCampaign $c, MailRecipient $r): string
    {
        $user = $r->user_id ? User::find($r->user_id) : null;
        if (! $user || $user->marketing_unsubscribed_at || ! $user->email) {
            $r->update(['status' => 'skipped', 'error' => 'No longer receiving emails']);

            return 'skipped';
        }

        try {
            $this->mail($c, $user->email, $user->name, $user, false);
            $r->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);

            return 'sent';
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (preg_match('/\b429\b|rate.?limit|too many|quota/i', $message)) {
                report($e);

                return 'stop';
            }
            $r->update(['status' => 'failed', 'error' => mb_substr($message, 0, 190)]);

            return 'failed';
        }
    }

    /** A test copy to one address (not counted as a recipient). */
    public function sendTest(MailCampaign $c, string $email, ?User $as): void
    {
        $this->mail($c, $email, (string) $as?->name, $as, true);
    }

    private function mail(MailCampaign $c, string $email, ?string $name, ?User $user, bool $test): void
    {
        $renderer = new MailRenderer;
        $first = MailRenderer::firstName($name);
        $url = $user ? self::unsubscribeUrl($user) : '#';
        $html = $renderer->render($c->toArray(), ['first_name' => $first, 'unsubscribe_url' => $url]);
        $subject = ($test ? '[Test] ' : '').$renderer->subject((string) $c->subject, $first);

        $fromName = trim((string) $c->from_name);

        Mail::html($html, function ($message) use ($email, $name, $subject, $url, $test, $fromName) {
            $message->to($email, $name ?: null)->subject($subject);
            if ($fromName !== '') {
                $message->from((string) config('mail.from.address'), $fromName);
            }
            if (! $test && $url !== '#') {
                $headers = $message->getSymfonyMessage()->getHeaders();
                $headers->addTextHeader('List-Unsubscribe', '<'.$url.'>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        });
    }

    public static function unsubscribeUrl(User $user): string
    {
        return URL::signedRoute('mail.unsubscribe', ['user' => (string) $user->getKey()]);
    }
}
