<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AssistantHandoffNotification extends Notification
{
    public function __construct(
        private readonly string $centerName,
        private readonly string $centerSlug,
        private readonly string $channel,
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
        $inboxUrl = $frontendUrl.'/admin/centers/'.urlencode($this->centerSlug).'/assistant';
        $channelLabel = $this->channel === 'whatsapp' ? 'WhatsApp' : 'website chat';

        return (new MailMessage)
            ->subject("Human assistance requested ({$channelLabel}) — {$this->centerName}")
            ->greeting("Hello,")
            ->line("A visitor asked to speak with a human via {$this->channelLabel} for {$this->centerName}. The assistant has stopped replying automatically on this conversation.")
            ->line('Open the handoff inbox to read the conversation and reply as a staff member.')
            ->action('Open handoff inbox', $inboxUrl);
    }
}
