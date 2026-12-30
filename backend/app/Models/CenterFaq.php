<?php

namespace App\Models;

use App\Jobs\IndexPublicAssistantFaq;
use App\Jobs\RemovePublicAssistantFaqFromIndex;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CenterFaq extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    protected $fillable = [
        'center_id',
        'locale',
        'category',
        'question',
        'answer',
        'keywords',
        'status',
        'published_at',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected static function booted(): void
    {
        static::created(function (CenterFaq $faq): void {
            IndexPublicAssistantFaq::dispatch((int) $faq->id)->afterCommit();
        });

        static::updated(function (CenterFaq $faq): void {
            if ($faq->wasChanged(['status', 'published_at', 'locale', 'question', 'answer', 'keywords'])) {
                IndexPublicAssistantFaq::dispatch((int) $faq->id)->afterCommit();
            }
        });

        static::deleted(function (CenterFaq $faq): void {
            // The indexing job sees the missing row and needs the old tenant/id pair.
            RemovePublicAssistantFaqFromIndex::dispatch((int) $faq->center_id, (int) $faq->id)->afterCommit();
        });
    }

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'published_at' => 'datetime',
            'indexed_at' => 'datetime',
        ];
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && $this->published_at !== null
            && $this->published_at->lte(now());
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_PUBLISHED)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }
}
