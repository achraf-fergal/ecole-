<?php

namespace App\Console\Commands;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneAssistantConversations extends Command
{
    protected $signature = 'assistant:prune-conversations
        {--days= : Override the configured retention period}
        {--pretend : Show the number of records that would be deleted without deleting them}';

    protected $description = 'Delete public assistant conversations and messages beyond the configured retention period.';

    public function handle(): int
    {
        $configuredDays = (int) config('services.assistant.retention_days', 30);
        $days = max(1, (int) ($this->option('days') ?: $configuredDays));
        $cutoff = now()->subDays($days);

        $conversationIds = AssistantConversation::query()
            ->where(function ($query) use ($cutoff): void {
                $query->where('last_activity_at', '<=', $cutoff)
                    ->orWhere(function ($query) use ($cutoff): void {
                        $query->whereNull('last_activity_at')
                            ->where('updated_at', '<=', $cutoff);
                    });
            })
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            $this->info('No expired assistant conversations found.');

            return self::SUCCESS;
        }

        $messageCount = AssistantMessage::query()
            ->whereIn('conversation_id', $conversationIds)
            ->count();

        if ($this->option('pretend')) {
            $this->info("Would delete {$conversationIds->count()} conversations and {$messageCount} messages.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($conversationIds): void {
            // Delete outbound replies before inbound messages because reply_to_message_id is restrictive.
            AssistantMessage::query()
                ->whereIn('conversation_id', $conversationIds)
                ->where('direction', AssistantMessage::DIRECTION_OUTBOUND)
                ->delete();

            AssistantMessage::query()
                ->whereIn('conversation_id', $conversationIds)
                ->where('direction', AssistantMessage::DIRECTION_INBOUND)
                ->delete();

            AssistantMessage::query()
                ->whereIn('conversation_id', $conversationIds)
                ->delete();

            AssistantConversation::query()
                ->whereIn('id', $conversationIds)
                ->delete();
        });

        $this->info("Deleted {$conversationIds->count()} conversations and {$messageCount} messages older than {$days} days.");

        return self::SUCCESS;
    }
}
