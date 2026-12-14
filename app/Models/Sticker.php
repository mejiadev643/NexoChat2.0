<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sticker extends Model
{
    protected $fillable = [
        'user_id',
        'sticker_collection_id',
        'storage_key',
        'mime_type',
        'size_bytes',
        'width',
        'height',
        'is_favorite',
    ];

    // La clave de almacenamiento nunca sale en respuestas ni eventos.
    protected $hidden = ['storage_key'];

    protected $casts = [
        'is_favorite' => 'boolean',
        'size_bytes' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(StickerCollection::class, 'sticker_collection_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
