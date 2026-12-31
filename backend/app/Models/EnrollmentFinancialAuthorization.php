<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class EnrollmentFinancialAuthorization extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'center_id',
        'enrollment_id',
        'course_id',
        'student_profile_id',
        'authorized_by_user_id',
        'pricing_mode',
        'authorization_note',
        'authorized_at',
    ];

    protected function casts(): array
    {
        return ['authorized_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Enrollment financial authorization evidence is append-only.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Enrollment financial authorization evidence is append-only.');
        });
    }
}
