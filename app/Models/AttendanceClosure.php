<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A period with no attendance check: holiday, year-end closure or an open stop. */
class AttendanceClosure extends Model
{
    protected $fillable = ['start_date', 'end_date', 'reason', 'created_by', 'resumed_by', 'resumed_at'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'resumed_at' => 'datetime'];

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    /** Whether this closure covers the given Y-m-d date. */
    public function covers(string $date): bool
    {
        return $this->start_date->toDateString() <= $date
            && ($this->end_date === null || $this->end_date->toDateString() >= $date);
    }
}
