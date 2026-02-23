<?php

use App\Http\Controllers\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ChatController;
use Illuminate\Support\Facades\Broadcast;

// Rutas públicas
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
use App\Http\Controllers\BroadcastAuthController;

Route::post('/broadcasting/auth', [BroadcastAuthController::class, 'authenticate'])
    ->middleware('auth:sanctum');

// Rutas protegidas
Route::middleware('auth:sanctum')->group(function () {
    // Autenticación
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);
    Route::get('/profile', [AuthController::class, 'userProfile']);
    Route::put('/profile', [AuthController::class, 'updateProfile']);

    // Chat
    // Conversaciones
    Route::get('/conversations', [ChatController::class, 'conversations']);
    Route::post('/conversations', [ChatController::class, 'createConversation']);

    // Mensajes
    Route::get('/conversations/{conversationId}/messages', [ChatController::class, 'messages']);
    Route::post('/conversations/{conversationId}/messages', [ChatController::class, 'sendMessage']);
    Route::delete('/messages/{messageId}', [ChatController::class, 'deleteMessage']);
    //prueba de vida
    Route::get('/ping', [AuthController::class, 'ping']);//validate token

    // busqueda de usuarios
    Route::get('/users/search', [ChatController::class, 'searchUsers']);


});
