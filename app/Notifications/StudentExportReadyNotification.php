<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StudentExportReadyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $exportId)
    {
        $this->afterCommit();
    }

    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your student export is ready')
            ->greeting('Hello '.$notifiable->name.',')
            ->line('Your requested student export has been generated.')
            ->action('View export status', route('api.v1.admin.student-exports.show', $this->exportId))
            ->line('Sign in with your account to download the file.');
    }
}
