<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Course extends Model
{
    use HasFactory;

    public const PRICING_FIXED = 'fixed';

    public const PRICING_FROM = 'from';

    public const PRICING_UPON_REQUEST = 'upon_request';

    public const PRICING_FREE = 'free';

    public const PROGRESSION_FREE = 'free';

    public const PROGRESSION_SEQUENTIAL = 'sequential';

    public const FINAL_EXAM_NONE = 'none';

    public const FINAL_EXAM_OPTIONAL = 'optional';

    public const FINAL_EXAM_REQUIRED = 'required';

    public const FINAL_EXAM_POLICIES = [
        self::FINAL_EXAM_NONE,
        self::FINAL_EXAM_OPTIONAL,
        self::FINAL_EXAM_REQUIRED,
    ];

    protected $fillable = [
        'center_id',
        'language_id',
        'level_id',

        'source_locale',

        'title',
        'slug',

        'short_description',
        'description',
        'description_content_json',
        'prerequisites',
        'target_audience',

        'study_format',
        'enrollment_mode',
        'duration_hours',
        'starts_on',
        'ends_on',

        'cover_image_url',
        'cover_image_alt',

        'price',
        'currency',
        'pricing_mode',
        'monthly_billing_enabled',
        'monthly_fee_amount',

        'is_curriculum_public',
        'progression_mode',
        'final_exam_policy',

        'meta_title',
        'meta_description',

        'status',
        'sort_order',
        'published_at',
        'first_published_at',
        'certificate_enabled',
        'certificate_title',
        'certificate_statement',
        'certificate_signatory_name',
        'certificate_signatory_title',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'monthly_billing_enabled' => 'boolean',
            'monthly_fee_amount' => 'decimal:2',
            'description_content_json' => 'array',
            'duration_hours' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'sort_order' => 'integer',
            'is_curriculum_public' => 'boolean',
            'published_at' => 'datetime',
            'first_published_at' => 'datetime',
            'certificate_enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Course $course): void {
            if ($course->enrollment_mode === null) {
                $course->enrollment_mode = $course->study_format === 'online' ? 'individual' : 'cohort_based';
            }
            if ($course->final_exam_policy === null) {
                $course->final_exam_policy = self::FINAL_EXAM_NONE;
            }
        });

        static::saving(function (Course $course): void {
            if ($course->status === 'published' && $course->first_published_at === null) {
                $course->first_published_at = $course->published_at ?? now();
            }
        });
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /**
     * Educational modules belonging to this course.
     */
    public function modules(): HasMany
    {
        return $this->hasMany(CourseModule::class)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(CourseTranslation::class);
    }

    public function outcomes(): HasMany
    {
        return $this->hasMany(CourseOutcome::class);
    }

    public function scopeForCenter(
        Builder $query,
        int $centerId
    ): Builder {
        return $query->where('center_id', $centerId);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    /**
     * Actual teaching groups for this course.
     */
    public function cohorts(): HasMany
    {
        return $this->hasMany(Cohort::class)
            ->orderBy('starts_at')
            ->orderBy('id');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class)->orderBy('created_at')->orderBy('id');
    }

    public function teachers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'course_teachers', 'course_id', 'teacher_user_id')
            ->withPivot(['center_id', 'assigned_by_user_id'])
            ->withTimestamps();
    }

    public function teachingAssignments(): HasMany
    {
        return $this->hasMany(TeachingAssignment::class);
    }

    public function finalExam(): HasOne
    {
        return $this->hasOne(Exercise::class, 'course_final_exam_course_id')
            ->where('assessment_type', Exercise::TYPE_COURSE_FINAL);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    public function isPublished(): bool
    {
        return $this->status === 'published'
            && $this->published_at !== null
            && $this->published_at->lte(now());
    }
}
