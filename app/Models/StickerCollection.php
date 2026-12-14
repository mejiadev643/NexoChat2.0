<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StickerCollection extends Model
{
    protected $fillable = ['user_id', 'name'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Stickers de la colección en orden estable de creación.
     */
    public function stickers(): HasMany
    {
        return $this->hasMany(Sticker::class)->orderBy('id');
    }
}
