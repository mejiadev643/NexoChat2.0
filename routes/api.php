<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AvatarController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\EmailChangeController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\MessageReactionController;
use App\Http\Controllers\PinnedMessageController;
use App\Http\Controllers\ProfileAvatarController;
use App\Http\Controllers\StickerController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas públicas
|--------------------------------------------------------------------------
| El navegador debe pedir primero /sanctum/csrf-cookie para obtener la
| cookie CSRF; la sesión se entrega en una cookie httpOnly.
*/
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/profile/email-change/confirm', [EmailChangeController::class, 'confirm'])->middleware('throttle:email-confirm');

/*
|--------------------------------------------------------------------------
| Rutas protegidas por sesión o token Sanctum
|--------------------------------------------------------------------------
| /broadcasting/auth lo registra Laravel con el middleware web, por lo que
| reutiliza la misma cookie de sesión que el resto de la API.
*/
Route::middleware('auth:sanctum')->group(function () {
    // Autenticación
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);
    Route::get('/profile', [AuthController::class, 'userProfile']);
    Route::get('/users/{userId}/avatar', [AvatarController::class, 'userAvatar'])->name('users.avatar');
    Route::get('/conversations/{conversationId}/avatar', [AvatarController::class, 'conversationAvatar'])->name('conversations.avatar');
    Route::put('/profile', [AuthController::class, 'updateProfile']);
    Route::post('/profile/avatar', [ProfileAvatarController::class, 'upload']);
    Route::post('/profile/email-change', [EmailChangeController::class, 'start'])->middleware('throttle:email-change');

    // Conversaciones
    Route::get('/conversations', [ChatController::class, 'conversations']);
    Route::post('/conversations', [ChatController::class, 'createConversation']);
    Route::delete('/conversations/{conversationId}', [ChatController::class, 'deleteConversation']);
    Route::get('/conversations/{conversationId}', [GroupController::class, 'show']);
    Route::patch('/conversations/{conversationId}', [GroupController::class, 'update']);
    Route::post('/conversations/{conversationId}/participants', [GroupController::class, 'addParticipants']);
    Route::delete('/conversations/{conversationId}/participants/{userId}', [GroupController::class, 'removeParticipant']);
    Route::post('/conversations/{conversationId}/leave', [GroupController::class, 'leave']);
    Route::patch('/conversations/{conversationId}/participants/{userId}/role', [GroupController::class, 'updateRole']);
    Route::post('/conversations/{conversationId}/transfer-ownership', [GroupController::class, 'proposeTransfer']);
    Route::post('/conversations/{conversationId}/transfer-ownership/accept', [GroupController::class, 'acceptTransfer']);
    Route::post('/conversations/{conversationId}/transfer-ownership/cancel', [GroupController::class, 'cancelTransfer']);
    Route::post('/conversations/{conversationId}/transfer-ownership/decline', [GroupController::class, 'declineTransfer']);
    Route::post('/conversations/{conversationId}/archive', [GroupController::class, 'archive']);
    Route::post('/conversations/{conversationId}/avatar', [GroupController::class, 'uploadAvatar']);

    // Mensajes
    Route::get('/conversations/{conversationId}/messages', [ChatController::class, 'messages']);
    Route::post('/conversations/{conversationId}/messages', [ChatController::class, 'sendMessage']);
    Route::post('/conversations/{conversationId}/read', [ChatController::class, 'markRead']);
    Route::put('/conversations/{conversationId}/pin', [PinnedMessageController::class, 'update']);
    Route::delete('/conversations/{conversationId}/pin', [PinnedMessageController::class, 'destroy']);
    Route::get('/messages/{messageId}/attachment', [ChatController::class, 'downloadAttachment']);
    Route::get('/messages/{messageId}/preview-image', [ChatController::class, 'previewImage'])
        ->name('messages.preview-image');
    Route::patch('/messages/{messageId}', [ChatController::class, 'editMessage']);
    Route::post('/messages/{messageId}/view', [ChatController::class, 'viewMessage']);
    Route::delete('/messages/{messageId}', [ChatController::class, 'deleteMessage']);
    Route::put('/messages/{messageId}/reaction', [MessageReactionController::class, 'update'])
        ->middleware('throttle:message-reactions');
    Route::delete('/messages/{messageId}/reaction', [MessageReactionController::class, 'destroy'])
        ->middleware('throttle:message-reactions');

    // Stickers
    Route::get('/stickers', [StickerController::class, 'index']);
    Route::post('/stickers', [StickerController::class, 'store']);
    Route::patch('/stickers/{stickerId}', [StickerController::class, 'update']);
    Route::delete('/stickers/{stickerId}', [StickerController::class, 'destroy']);
    Route::post('/stickers/{stickerId}/copy', [StickerController::class, 'copy']);
    Route::get('/stickers/{stickerId}/image', [StickerController::class, 'image'])
        ->name('stickers.image');
    Route::post('/sticker-collections', [StickerController::class, 'storeCollection']);
    Route::delete('/sticker-collections/{collectionId}', [StickerController::class, 'destroyCollection']);

    // Prueba de vida de la sesión
    Route::get('/ping', [AuthController::class, 'ping']);

    // Búsqueda de usuarios
    Route::get('/users/search', [ChatController::class, 'searchUsers']);
});
