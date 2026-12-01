<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DirectMessage extends Model
{
    protected $fillable = ['sender_id', 'receiver_id', 'content', 'read', 'is_pinned', 'attachments'];
    protected $casts = ['read' => 'boolean', 'is_pinned' => 'boolean', 'attachments' => 'array'];

    public function sender() { return $this->belongsTo(User::class, 'sender_id'); }
    public function receiver() { return $this->belongsTo(User::class, 'receiver_id'); }
}
