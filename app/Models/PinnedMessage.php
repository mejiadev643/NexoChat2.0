<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensaje fijado de una conversación. Hay como máximo uno por conversación;
 * `pinned_by` es sólo un identificador interno y nunca se serializa al cliente.
 */
class PinnedMessage extends Model
{
    protected $fillable = ['conversation_id', 'message_id', 'pinned_by'];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function pinnedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pinned_by');
    }
}
