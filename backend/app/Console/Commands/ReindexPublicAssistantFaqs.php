<?php

namespace App\Console\Commands;

use App\Jobs\IndexPublicAssistantFaq;
use App\Models\CenterFaq;
use Illuminate\Console\Command;

class ReindexPublicAssistantFaqs extends Command
{
    protected $signature = 'assistant:reindex-faqs {--center=} {--failed-only}';

    protected $description = 'Queue public Assistant FAQ reindexing for one center or all centers.';

    public function handle(): int
    {
        $query = CenterFaq::query()->where(function ($builder): void {
            $builder->published()->orWhere('index_status', 'failed');
        });

        if ($this->option('center')) {
            $query->where('center_id', (int) $this->option('center'));
        }
        if ($this->option('failed-only')) {
            $query->where('index_status', 'failed');
        }

        $count = 0;
        $query->orderBy('id')->chunkById(100, function ($faqs) use (&$count): void {
            foreach ($faqs as $faq) {
                IndexPublicAssistantFaq::dispatch((int) $faq->id)->onQueue('assistant-index');
                $count++;
            }
        });

        $this->info("Queued {$count} FAQ indexing jobs.");

        return self::SUCCESS;
    }
}
