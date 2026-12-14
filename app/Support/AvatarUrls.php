<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AvatarUrls
{
    public static function forUser(?User $user): ?string
    {
        return $user && self::isPrivateImageKey($user->avatar, 'profile-avatars')
            ? route('users.avatar', ['userId' => $user->id], false)
            : null;
    }

    public static function forConversation(?Conversation $conversation): ?string
    {
        return $conversation && self::isPrivateImageKey($conversation->avatar, 'group-avatars')
            ? route('conversations.avatar', ['conversationId' => $conversation->id], false)
            : null;
    }

    private static function isPrivateImageKey(?string $key, string $directory): bool
    {
        if (!$key || !str_starts_with($key, $directory.'/')) return false;

        $filename = substr($key, strlen($directory) + 1);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $uuid = pathinfo($filename, PATHINFO_FILENAME);

        return basename($filename) === $filename
            && Str::isUuid($uuid)
            && in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)
            && Storage::disk('local')->exists($key);
    }
}
