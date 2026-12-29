<?php

namespace App\Notifications;

use App\Models\SupportRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class RequestReopened extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        private readonly SupportRequest $supportRequest,
        private readonly User $reopenedBy,
        private readonly string $reason,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your IT support request was reopened: '.$this->supportRequest->ticket_no)
            ->greeting('An IT support request was reopened.')
            ->line('Ticket: '.$this->supportRequest->ticket_no)
            ->line("Reopened by {$this->reopenedBy->full_name}.")
            ->line('Reason: '.$this->reason)
            ->line(($this->supportRequest->technician?->full_name ?? 'The assigned technician').' will continue handling the request.')
            ->action('View request', route('it-support-requests.show', $this->supportRequest));
    }
}
