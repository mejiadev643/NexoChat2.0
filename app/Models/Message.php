<?php

namespace App\Models;

use App\Casts\EncryptedContent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;


class Message extends Model
{
    protected $fillable = [
        'conversation_id', 'user_id', 'content', 'type', 'file_path', 'is_read',
        'reply_to_message_id', 'sticker_id', 'link_preview', 'link_preview_image',
        'edited_at', 'view_once', 'mention_all',
    ];

    protected $hidden = ['file_path', 'link_preview_image'];

    protected $casts = [
        'content' => EncryptedContent::class,
        'link_preview' => 'array',
        'edited_at' => 'datetime',
        'view_once' => 'boolean',
        'mention_all' => 'boolean',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }

    public function attachment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MessageAttachment::class);
    }

    /**
     * Sticker enviado con el mensaje (null si no es un mensaje de sticker).
     */
    public function sticker(): BelongsTo
    {
        return $this->belongsTo(Sticker::class);
    }

    public function deletedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'deleted_messages')->withTimestamps();
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MessageReaction::class);
    }

    /**
     * Menciones del mensaje, ordenadas por creación para una salida estable.
     */
    public function mentions(): HasMany
    {
        return $this->hasMany(MessageMention::class)->orderBy('id');
    }

    /**
     * Reacción del usuario indicado en este mensaje (una como máximo por el
     * índice único). Devuelve null si no ha reaccionado.
     */
    public function reactionFor(int $userId): ?MessageReaction
    {
        return $this->reactions()->where('user_id', $userId)->first();
    }

    public function isDeletedBy($userId): bool
    {
        return $this->deletedByUsers()->where('user_id', $userId)->exists();
    }

    /**
     * Vistas de un mensaje de una sola vez (una por destinatario).
     */
    public function views(): HasMany
    {
        return $this->hasMany(MessageView::class);
    }

    /**
     * Indica si el usuario indicado ya vio este mensaje.
     */
    public function viewedBy(User|int $user): bool
    {
        $userId = $user instanceof User ? (int) $user->id : (int) $user;

        return $this->views()->where('user_id', $userId)->exists();
    }
}
