<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens; // ← AÑADIR ESTA IMPORTACIÓN
use Illuminate\Database\Eloquent\Relations\BelongsToMany; // ← AÑADIR ESTA IMPORTACIÓN
use Illuminate\Database\Eloquent\Relations\HasMany; // ← AÑADIR ESTA IMPORTACIÓN
use App\Support\AvatarUrls;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable; // ← AÑADIR HasApiTokens

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'avatar',
        'phone',
        'status'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pending_email',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Relación con conversaciones
     */
    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(Conversation::class, 'conversation_participants')
            ->withTimestamps()
            ->withPivot('last_read_at', 'role');
    }

    /**
     * Relación con mensajes
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Colecciones de stickers del usuario.
     */
    public function stickerCollections(): HasMany
    {
        return $this->hasMany(StickerCollection::class);
    }

    /**
     * Stickers propios del usuario.
     */
    public function stickers(): HasMany
    {
        return $this->hasMany(Sticker::class);
    }

    /**
     * URL autenticada para servir el avatar privado, o null si no hay imagen segura.
     */
    public function getAvatarUrlAttribute(): ?string
    {
        return AvatarUrls::forUser($this);
    }

    /**
     * Verificar si el usuario está en línea
     */
    public function isOnline(): bool
    {
        return cache()->has('user-is-online-' . $this->id);
    }

    /**
     * Scope para buscar usuarios por nombre o email
     */
    public function scopeSearch($query, $search)
    {
        return $query->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
    }
}
