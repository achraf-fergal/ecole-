<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Certificate extends Model
{
    use HasFactory;

    public const STATUS_ISSUED = 'issued';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'center_id', 'course_id', 'student_profile_id', 'user_id', 'final_exam_attempt_id',
        'certificate_number', 'verification_token', 'student_name_snapshot', 'course_title_snapshot',
        'center_name_snapshot', 'center_logo_url_snapshot', 'certificate_title_snapshot',
        'completion_statement_snapshot', 'signatory_name_snapshot', 'signatory_title_snapshot',
        'issued_at', 'status', 'revoked_at', 'revocation_reason',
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

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }
}
