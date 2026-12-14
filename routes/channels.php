<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Canal privado del usuario autenticado.
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Canal de una conversación: solo participantes con acceso.
Broadcast::channel('conversation.{conversationId}', function (User $user, $conversationId) {
    return $user->conversations()->where('conversations.id', $conversationId)->exists();
});

// Canal privado de notificaciones del usuario.
Broadcast::channel('user.{userId}', function (User $user, $userId) {
    return (int) $user->id === (int) $userId;
});

// Canal de presencia: cualquier usuario autenticado puede unirse (presence-online).
// Devuelve solo id y name; nunca email, teléfono ni otra PII.
// La presencia real la mantiene este canal (here/joining/leaving); User::isOnline()
// queda únicamente como respaldo REST para cuando el WebSocket aún no está listo.
Broadcast::channel('online', function (User $user) {
    return [
        'id' => (int) $user->id,
        'name' => $user->name,
    ];
});
