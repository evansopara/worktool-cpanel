<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class LeaveApplication extends Model
{
    public const TYPES = ['day_off', 'leave_of_absence', 'compassionate_leave', 'exam_leave'];

    protected $fillable = [
        'user_id', 'leave_type', 'reason', 'start_date', 'end_date', 'dates',
        'total_days', 'proof_image_url', 'status', 'applied_at',
        'reviewed_at', 'reviewed_by', 'review_comment',
    ];
    protected $casts = [
        'start_date' => 'datetime', 'end_date' => 'datetime', 'dates' => 'array',
        'applied_at' => 'datetime', 'reviewed_at' => 'datetime',
    ];

    public function user() { return $this->belongsTo(User::class); }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }

    /**
     * Whether the leave covers this day (Y-m-d): one of the chosen days, or
     * inside the range when no days were chosen.
     */
    public function covers(string $day): bool
    {
        if (!empty($this->dates)) {
            return in_array($day, $this->dates, true);
        }
        return Carbon::parse($this->start_date)->toDateString() <= $day
            && Carbon::parse($this->end_date)->toDateString() >= $day;
    }
}
