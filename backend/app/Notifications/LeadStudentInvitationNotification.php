<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LeadStudentInvitationNotification extends Notification
{
    public function __construct(
        private readonly string $centerName,
        private readonly ?string $courseTitle,
        private readonly string $leadName,
        private readonly string $rawToken,
        private readonly string $expiresAtIso,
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
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $acceptUrl = "{$frontendUrl}/student-invitations/" . urlencode($this->rawToken);

        $message = (new MailMessage)
            ->subject("Student invitation from {$this->centerName}")
            ->greeting("Hello {$this->leadName},")
            ->line("You have been invited by {$this->centerName} to create or verify your student account.");

        if ($this->courseTitle) {
            $message->line("Requested course: {$this->courseTitle}");
        }

        return $message
            ->action('Accept Student Invitation', $acceptUrl)
            ->line("This invitation expires on {$this->expiresAtIso}.")
            ->line('You will need to sign in or register using this exact email address and verify your email before accepting.');
    }
}
