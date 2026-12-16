<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PublicApplicationVerificationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $applicationReference,
        public readonly string $verificationUrl,
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Verify your public application email')
            ->greeting('Thank you for applying.')
            ->line('Your application reference is '.$this->applicationReference.'.')
            ->action('Verify email address', $this->verificationUrl)
            ->line('The verification link expires in 24 hours. You can check your application status after verifying this email.');
    }
}
