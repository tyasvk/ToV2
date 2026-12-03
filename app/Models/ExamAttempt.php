<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class ExamAttempt extends Model
{
    use HasFactory;

    public const PASSING_GRADE_TWK = 65;
    public const PASSING_GRADE_TIU = 80;
    public const PASSING_GRADE_TKP = 166;

    protected $fillable = [
        'user_id',
        'tryout_id',
        'answers',
        'twk_score',
        'tiu_score',
        'tkp_score',
        'total_score',
        'status',
        'is_passed',
        'completed_at',
        'left_count',
    ];

    protected $casts = [
        'answers' => 'array',
        'is_passed' => 'boolean',
        'completed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function tryout()
    {
        return $this->belongsTo(Tryout::class);
    }

    public function getIsPassedAttribute()
    {
        if ($this->tryout && $this->tryout->category === 'skb') {
            return $this->total_score >= ($this->tryout->passing_grade ?? 0);
        }

        return $this->twk_score >= self::PASSING_GRADE_TWK && 
               $this->tiu_score >= self::PASSING_GRADE_TIU && 
               $this->tkp_score >= self::PASSING_GRADE_TKP;
    }

    public function getEffectiveDurationSecondsAttribute(): int
    {
        if (!$this->created_at) {
            return 0;
        }

        $rawMinutes = (int) ($this->tryout->duration ?? $this->tryout->duration_minutes ?? 100);
        $maxSeconds = ($rawMinutes > 0 ? min($rawMinutes, 100) : 100) * 60;

        $endTime = $this->completed_at ?? now();
        $rawSeconds = max(1, (int) Carbon::parse($this->created_at)->diffInSeconds($endTime, false));

        return min($rawSeconds, $maxSeconds);
    }
}