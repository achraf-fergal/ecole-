<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Certificate extends Model
{
    use HasFactory;

    public const STATUS_ISSUED = 'issued';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'center_id', 'course_id', 'student_profile_id', 'user_id', 'final_exam_attempt_id',
        'course_final_exam_revision_id', 'supersedes_certificate_id',
        'certificate_number', 'verification_token', 'student_name_snapshot', 'course_title_snapshot',
        'center_name_snapshot', 'center_logo_url_snapshot', 'certificate_title_snapshot',
        'completion_statement_snapshot', 'signatory_name_snapshot', 'signatory_title_snapshot',
        'template_version_snapshot', 'locale_snapshot',
        'issued_at', 'status', 'revoked_at', 'revocation_reason',
    ];

    protected $hidden = [
        'verification_token', 'user_id', 'student_profile_id', 'final_exam_attempt_id',
        'course_final_exam_revision_id', 'center_logo_url_snapshot', 'revocation_reason',
        'supersedes_certificate_id', 'template_version_snapshot', 'locale_snapshot',
        'created_at', 'updated_at',
    ];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(ExerciseAttempt::class, 'final_exam_attempt_id');
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(CourseFinalExamRevision::class, 'course_final_exam_revision_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_certificate_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'supersedes_certificate_id');
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }
}
