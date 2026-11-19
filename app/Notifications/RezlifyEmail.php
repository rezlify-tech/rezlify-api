<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Every Rezlify email: a subject, a short heading, a few lines and one button.
 * Sent through the queue (so a slow mail provider never slows the website down),
 * and only after the database change that caused it has been saved.
 * The text is written by App\Support\Emails.
 */
class RezlifyEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param array<int, string> $lines */
    public function __construct(
        public string $kind,
        public string $subject,
        public string $heading,
        public array $lines,
        public ?string $actionText = null,
        public ?string $actionPath = null,
        public ?string $footer = null,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->subject)
            ->greeting($this->heading);

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        if ($this->actionText && $this->actionPath) {
            // A full address (e.g. the admin app) as it is; a path is on the main website.
            $mail->action($this->actionText, str_starts_with($this->actionPath, 'https://') || str_starts_with($this->actionPath, 'http://')
                ? $this->actionPath
                : config('rezlify.web_url').$this->actionPath);
        }

        $mail->salutation('— The '.config('app.name', 'Rezlify').' team');

        if ($this->footer) {
            $mail->line($this->footer);
        }

        return $mail;
    }
}
