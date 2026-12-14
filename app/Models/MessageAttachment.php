<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageAttachment extends Model
{
    protected $fillable = ['message_id', 'original_name', 'mime_type', 'size_bytes', 'storage_key'];

    protected $hidden = ['storage_key'];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
