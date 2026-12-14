<?php

namespace App\OpenApi;

use OpenApi\Attributes as OA;

// Metadatos y esquemas compartidos de la API.
// l5-swagger escanea app/ y recoge estas anotaciones.
#[OA\Info(
    version: '1.0.0',
    title: 'NexoChat API',
    description: 'API de chat interno. El navegador se autentica con cookie de sesión httpOnly y token CSRF (Sanctum SPA); los tokens Bearer quedan reservados para clientes no navegador.'
)]
#[OA\Server(url: 'http://localhost:8000', description: 'Entorno local')]
#[OA\SecurityScheme(
    securityScheme: 'sessionCookie',
    type: 'apiKey',
    in: 'cookie',
    name: 'nexochat-session',
    description: 'Cookie de sesión httpOnly emitida por Laravel. Requiere llamar antes a /sanctum/csrf-cookie y enviar X-XSRF-TOKEN en POST, PUT y DELETE.'
)]
#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum',
    description: 'Token Bearer para clientes no navegador o integraciones.'
)]
#[OA\Schema(
    schema: 'User',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1),
        new OA\Property(property: 'name', type: 'string', example: 'Ana Pérez'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'ana@example.test'),
        new OA\Property(property: 'email_verified_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: '/api/users/1/avatar'),
        new OA\Property(property: 'phone', type: 'string', nullable: true, example: '+57 300 000 0000'),
        new OA\Property(property: 'status', type: 'string', example: 'online'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
    ]
)]
#[OA\Schema(
    schema: 'Profile',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'email', type: 'string', format: 'email'),
        new OA\Property(property: 'phone', type: 'string', nullable: true),
        new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: '/api/users/1/avatar'),
    ]
)]
#[OA\Schema(
    schema: 'ValidationError',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Error de validación'),
        new OA\Property(
            property: 'errors',
            type: 'object',
            additionalProperties: new OA\AdditionalProperties(
                type: 'array',
                items: new OA\Items(type: 'string')
            ),
            example: ['email' => ['El correo ya está registrado.']]
        ),
    ]
)]
#[OA\Schema(
    schema: 'MessageReadEvent',
    type: 'object',
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer'),
        new OA\Property(property: 'user_id', type: 'integer'),
        new OA\Property(property: 'unread_count', type: 'integer'),
    ]
)]
#[OA\Schema(
    schema: 'OwnershipTransferOfferedEvent',
    description: 'Evento ownership.transfer.offered, privado para user.{target_id}. Payload exacto de oferta; sin email ni teléfono.',
    type: 'object',
    required: ['conversation_id', 'group_name', 'requested_by'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer'),
        new OA\Property(property: 'group_name', type: 'string', nullable: true),
        new OA\Property(
            property: 'requested_by',
            type: 'object',
            required: ['id', 'name', 'avatar_url'],
            properties: [
                new OA\Property(property: 'id', type: 'integer'),
                new OA\Property(property: 'name', type: 'string'),
                new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: '/api/users/1/avatar'),
            ]
        ),
    ]
)]
#[OA\Schema(
    schema: 'OwnershipTransferAcceptedEvent',
    description: 'Evento ownership.transfer.accepted, privado para conversation.{conversation_id} y sus miembros actuales; emitido después del commit.',
    type: 'object',
    required: ['conversation_id', 'previous_creator_id', 'created_by'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer'),
        new OA\Property(property: 'previous_creator_id', type: 'integer'),
        new OA\Property(property: 'created_by', type: 'integer'),
    ]
)]
#[OA\Schema(
    schema: 'OwnershipTransferCancelledEvent',
    description: 'Evento ownership.transfer.cancelled, privado para user.{requested_by_id} y user.{target_id}; se emite después del commit con payload exacto {conversation_id, requested_by_id, target_id}.',
    type: 'object',
    required: ['conversation_id', 'requested_by_id', 'target_id'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer'),
        new OA\Property(property: 'requested_by_id', type: 'integer'),
        new OA\Property(property: 'target_id', type: 'integer'),
    ]
)]
#[OA\Schema(
    schema: 'OwnershipTransferDeclinedEvent',
    description: 'Evento ownership.transfer.declined, privado para user.{requested_by_id} y user.{target_id}; se emite después de declinar la oferta.',
    type: 'object',
    required: ['conversation_id', 'requested_by_id', 'target_id'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer'),
        new OA\Property(property: 'requested_by_id', type: 'integer'),
        new OA\Property(property: 'target_id', type: 'integer'),
    ]
)]
#[OA\Schema(
    schema: 'MessageResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Operación realizada correctamente'),
    ]
)]
#[OA\Schema(
    schema: 'ProfileAvatarUploadResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Foto personal actualizada.'),
        new OA\Property(
            property: 'avatar_url',
            type: 'string',
            example: '/api/users/1/avatar',
            description: 'URL relativa del endpoint autenticado del avatar personal; nunca una clave o ruta de almacenamiento.'
        ),
    ]
)]
#[OA\Schema(
    schema: 'GroupAvatarUploadResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Foto del grupo actualizada.'),
        new OA\Property(
            property: 'avatar_url',
            type: 'string',
            example: '/api/conversations/3/avatar',
            description: 'URL relativa del endpoint autenticado del avatar grupal; nunca una clave o ruta de almacenamiento.'
        ),
    ]
)]
#[OA\Schema(
    schema: 'PendingOwnershipTransfer',
    type: 'object',
    required: ['id', 'requested_by_id', 'target_id', 'created_at'],
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'requested_by_id', type: 'integer'),
        new OA\Property(property: 'target_id', type: 'integer'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ]
)]
#[OA\Schema(
    schema: 'GroupProfile',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'name', type: 'string', nullable: true),
        new OA\Property(property: 'is_group', type: 'boolean', example: true),
        new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: '/api/conversations/3/avatar'),
        new OA\Property(property: 'created_by', type: 'integer'),
        new OA\Property(property: 'archived_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'participants', type: 'array', items: new OA\Items(ref: '#/components/schemas/SafeParticipant')),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        new OA\Property(
            property: 'pending_transfer',
            ref: '#/components/schemas/PendingOwnershipTransfer',
            description: 'Se incluye sólo para el creador actual y el destinatario de la oferta pendiente; se omite para los demás miembros.'
        ),
    ]
)]
#[OA\Schema(
    schema: 'SafeParticipant',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: '/api/users/1/avatar'),
        new OA\Property(property: 'is_online', type: 'boolean', nullable: true),
        new OA\Property(property: 'role', type: 'string', nullable: true, enum: ['creator', 'admin', 'member']),
    ]
)]
#[OA\Schema(
    schema: 'MessageReplyPreview',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'user_id', type: 'integer'),
        new OA\Property(property: 'user', ref: '#/components/schemas/SafeParticipant'),
        new OA\Property(property: 'excerpt', type: 'string'),
    ]
)]
#[OA\Schema(
    schema: 'MessageAttachment',
    description: 'Adjunto privado. Para type = audio, mime_type es el MIME canónico guardado (audio/mpeg, audio/ogg, audio/wav o audio/webm); el servidor no valida ni expone la duración del audio (tope de 120 s sólo en UI, D5).',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'mime_type', type: 'string'),
        new OA\Property(property: 'size_bytes', type: 'integer'),
    ]
)]
#[OA\Schema(
    schema: 'LinkPreview',
    description: 'Tarjeta de vista previa del primer enlace http(s) del mensaje. image_url apunta al endpoint autenticado /api/messages/{id}/preview-image o null; nunca incluye la clave de almacenamiento.',
    type: 'object',
    required: ['url', 'title', 'description', 'site_name', 'image_url'],
    properties: [
        new OA\Property(property: 'url', type: 'string', example: 'https://example.test/noticia'),
        new OA\Property(property: 'title', type: 'string', nullable: true, maxLength: 200, example: 'Título de la página'),
        new OA\Property(property: 'description', type: 'string', nullable: true, maxLength: 400, example: 'Descripción breve de la página.'),
        new OA\Property(property: 'site_name', type: 'string', nullable: true, example: 'Ejemplo'),
        new OA\Property(
            property: 'image_url',
            type: 'string',
            nullable: true,
            example: '/api/messages/10/preview-image',
            description: 'URL relativa al host del endpoint autenticado que sirve la imagen privada; null si no hay imagen.'
        ),
    ]
)]
#[OA\Schema(
    schema: 'MessagePreviewEvent',
    description: 'Evento message.preview emitido en el canal privado conversation.{id} al terminar el job de vista previa. Payload exacto { conversation_id, message_id, link_preview }; link_preview es null si no se pudo obtener.',
    type: 'object',
    required: ['conversation_id', 'message_id', 'link_preview'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer', example: 7),
        new OA\Property(property: 'message_id', type: 'integer', example: 12),
        new OA\Property(property: 'link_preview', ref: '#/components/schemas/LinkPreview', nullable: true),
    ]
)]
#[OA\Schema(
    schema: 'ReactionSummary',
    description: 'Contador por emoji visible para el usuario autenticado; nunca incluye identidades de terceros. Orden: primero los seis rápidos (👍, ❤️, 😂, 😮, 😢, 🙏) en ese orden y después el resto por count descendente y, en empate, por punto de código ascendente.',
    type: 'object',
    required: ['emoji', 'count', 'reacted_by_me'],
    properties: [
        new OA\Property(property: 'emoji', type: 'string', maxLength: 32, example: '👍', description: 'Cualquier emoji válido; los seis rápidos son sólo atajos de UI.'),
        new OA\Property(property: 'count', type: 'integer', minimum: 1, example: 3),
        new OA\Property(property: 'reacted_by_me', type: 'boolean', example: true),
    ]
)]
#[OA\Schema(
    schema: 'ReactionCount',
    description: 'Contador agregado sin datos del visor, usado en el evento message.reaction. Mismo orden que ReactionSummary.',
    type: 'object',
    required: ['emoji', 'count'],
    properties: [
        new OA\Property(property: 'emoji', type: 'string', maxLength: 32, example: '👍', description: 'Cualquier emoji válido almacenado para el mensaje.'),
        new OA\Property(property: 'count', type: 'integer', minimum: 1, example: 2),
    ]
)]
#[OA\Schema(
    schema: 'MessageReactionsResponse',
    description: 'Estado de reacciones del mensaje tras PUT/DELETE, con cualquier emoji válido y sólo los que tienen count >= 1. Orden: seis rápidos primero y después el resto por count descendente y, en empate, por punto de código.',
    type: 'object',
    required: ['message_id', 'reactions'],
    properties: [
        new OA\Property(property: 'message_id', type: 'integer', example: 12),
        new OA\Property(property: 'reactions', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReactionSummary')),
    ]
)]
#[OA\Schema(
    schema: 'MessageReactionEvent',
    description: 'Evento message.reaction emitido después del commit en el canal privado conversation.{id}. Sin reacted_by_me, identidades ni rutas internas.',
    type: 'object',
    required: ['conversation_id', 'message_id', 'user_id', 'emoji', 'reactions'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer', example: 7),
        new OA\Property(property: 'message_id', type: 'integer', example: 12),
        new OA\Property(property: 'user_id', type: 'integer', example: 4),
        new OA\Property(property: 'emoji', type: 'string', nullable: true, maxLength: 32, example: '❤️', description: 'Emoji resultante (cualquier emoji válido), o null si el usuario quitó su reacción.'),
        new OA\Property(property: 'reactions', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReactionCount')),
    ]
)]
#[OA\Schema(
    schema: 'MessageMention',
    description: 'Mención de un mensaje de grupo; sólo expone id y nombre, nunca email ni teléfono.',
    type: 'object',
    required: ['id', 'name'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 2),
        new OA\Property(property: 'name', type: 'string', example: 'Ana Pérez'),
    ]
)]
#[OA\Schema(
    schema: 'PinnedMessageResponse',
    description: 'Estado del mensaje fijado tras PUT o DELETE /api/conversations/{id}/pin. `pinned` usa la misma serialización que el resto de mensajes o null si no hay fijado.',
    type: 'object',
    required: ['pinned'],
    properties: [
        new OA\Property(
            property: 'pinned',
            nullable: true,
            allOf: [new OA\Schema(ref: '#/components/schemas/Message')]
        ),
    ]
)]
#[OA\Schema(
    schema: 'PinnedMessageEvent',
    description: 'Evento message.pinned o message.unpinned, emitido después del commit en el canal privado conversation.{conversation_id}. Payload exacto {conversation_id, message_id, pinned_by}; sin PII. En unpinned, pinned_by identifica a quien quitó el fijado.',
    type: 'object',
    required: ['conversation_id', 'message_id', 'pinned_by'],
    properties: [
        new OA\Property(property: 'conversation_id', type: 'integer', example: 7),
        new OA\Property(property: 'message_id', type: 'integer', example: 12),
        new OA\Property(property: 'pinned_by', type: 'integer', example: 4, description: 'Usuario que fijó o quitó el mensaje; sólo el identificador interno.'),
    ]
)]
#[OA\Schema(
    schema: 'StickerSummary',
    description: 'Sticker embebido en un mensaje (REST y eventos). Sólo expone id y la URL relativa del endpoint autenticado; nunca la clave de almacenamiento.',
    type: 'object',
    required: ['id', 'image_url'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 5),
        new OA\Property(property: 'image_url', type: 'string', nullable: true, example: '/api/stickers/5/image'),
    ]
)]
#[OA\Schema(
    schema: 'Sticker',
    description: 'Sticker propio serializado. image_url es relativo al endpoint autenticado o null; nunca incluye storage_key.',
    type: 'object',
    required: ['id', 'image_url', 'is_favorite', 'collection_id'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 5),
        new OA\Property(property: 'image_url', type: 'string', nullable: true, example: '/api/stickers/5/image'),
        new OA\Property(property: 'is_favorite', type: 'boolean', example: false),
        new OA\Property(property: 'collection_id', type: 'integer', nullable: true, example: 3),
    ]
)]
#[OA\Schema(
    schema: 'StickerCollection',
    description: 'Colección propia con sus stickers en orden estable.',
    type: 'object',
    required: ['id', 'name', 'stickers'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 3),
        new OA\Property(property: 'name', type: 'string', maxLength: 60, example: 'Favoritos del equipo'),
        new OA\Property(property: 'stickers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Sticker')),
    ]
)]
#[OA\Schema(
    schema: 'StickerCollectionSummary',
    description: 'Colección recién creada.',
    type: 'object',
    required: ['id', 'name'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 3),
        new OA\Property(property: 'name', type: 'string', maxLength: 60, example: 'Favoritos del equipo'),
    ]
)]
#[OA\Schema(
    schema: 'StickersIndexResponse',
    description: 'Favoritos propios (independientes de la colección) y colecciones del usuario con sus stickers.',
    type: 'object',
    required: ['favorites', 'collections'],
    properties: [
        new OA\Property(property: 'favorites', type: 'array', items: new OA\Items(ref: '#/components/schemas/Sticker')),
        new OA\Property(property: 'collections', type: 'array', items: new OA\Items(ref: '#/components/schemas/StickerCollection')),
    ]
)]
#[OA\Schema(
    schema: 'Message',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 10),
        new OA\Property(property: 'conversation_id', type: 'integer', example: 3),
        new OA\Property(property: 'user_id', type: 'integer', example: 1),
        new OA\Property(property: 'content', type: 'string', example: 'Hola, ¿cómo estás?', description: 'Vacío ("") cuando type = sticker.'),
        new OA\Property(property: 'type', type: 'string', enum: ['text', 'image', 'video', 'file', 'audio', 'sticker'], example: 'text', description: 'Con adjunto se deriva del MIME detectado en servidor; con sticker_id el servidor fija `sticker`. `audio` no implica validación de duración: el servidor no analiza el audio y el tope de 120 s es sólo de UI (D5).'),
        new OA\Property(property: 'reply_to_message_id', type: 'integer', nullable: true),
        new OA\Property(property: 'reply_to', ref: '#/components/schemas/MessageReplyPreview', nullable: true),
        new OA\Property(property: 'attachment', ref: '#/components/schemas/MessageAttachment', nullable: true),
        new OA\Property(property: 'sticker', ref: '#/components/schemas/StickerSummary', nullable: true, description: 'Sticker del mensaje o null; nunca incluye storage_key.'),
        new OA\Property(property: 'link_preview', ref: '#/components/schemas/LinkPreview', nullable: true, description: 'Vista previa del primer enlace del mensaje; null en mensajes antiguos, sin enlace o mientras el job no termina.'),
        new OA\Property(property: 'reactions', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReactionSummary'), description: 'Contadores con cualquier emoji válido; orden: seis rápidos primero y después count descendente con desempate por punto de código. [] sin reacciones.'),
        new OA\Property(property: 'mentions', type: 'array', items: new OA\Items(ref: '#/components/schemas/MessageMention'), description: 'Menciones del mensaje en grupos; [] sin menciones. Sólo id y nombre.'),
        new OA\Property(property: 'is_read', type: 'boolean', example: false),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'user', ref: '#/components/schemas/SafeParticipant'),
    ]
)]
#[OA\Schema(
    schema: 'MessageEventPayload',
    description: 'Mensaje incluido dentro de los eventos message.sent y message.new. Conserva reactions, mentions, sticker y link_preview dentro del mensaje; las menciones sólo exponen id y nombre y sticker nunca incluye storage_key.',
    type: 'object',
    required: ['id', 'conversation_id', 'user_id', 'content', 'type', 'reply_to_message_id', 'attachment', 'sticker', 'link_preview', 'reactions', 'mentions', 'user', 'created_at'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 10),
        new OA\Property(property: 'conversation_id', type: 'integer', example: 3),
        new OA\Property(property: 'user_id', type: 'integer', example: 1),
        new OA\Property(property: 'content', type: 'string', example: 'Hola, ¿cómo estás?', description: 'Vacío ("") cuando type = sticker.'),
        new OA\Property(property: 'type', type: 'string', enum: ['text', 'image', 'video', 'file', 'audio', 'sticker'], example: 'text'),
        new OA\Property(property: 'reply_to_message_id', type: 'integer', nullable: true),
        new OA\Property(property: 'attachment', ref: '#/components/schemas/MessageAttachment', nullable: true),
        new OA\Property(property: 'sticker', ref: '#/components/schemas/StickerSummary', nullable: true, description: 'Sticker del mensaje o null; nunca incluye storage_key.'),
        new OA\Property(property: 'link_preview', ref: '#/components/schemas/LinkPreview', nullable: true, description: 'null en mensajes recién creados hasta que llegue message.preview o en mensajes sin enlace.'),
        new OA\Property(property: 'reactions', type: 'array', items: new OA\Items(ref: '#/components/schemas/ReactionSummary'), description: '[] en mensajes recién creados.'),
        new OA\Property(property: 'mentions', type: 'array', items: new OA\Items(ref: '#/components/schemas/MessageMention'), description: 'Menciones del mensaje en grupos; [] sin menciones. Sólo id y nombre.'),
        new OA\Property(property: 'user', ref: '#/components/schemas/SafeParticipant'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ]
)]
#[OA\Schema(
    schema: 'MessageSentEvent',
    description: 'Evento message.sent, emitido en el canal privado conversation.{id} al crear un mensaje. Payload: { message }.',
    type: 'object',
    required: ['message'],
    properties: [
        new OA\Property(property: 'message', ref: '#/components/schemas/MessageEventPayload'),
    ]
)]
#[OA\Schema(
    schema: 'MessageNewEvent',
    description: 'Evento message.new, emitido a cada miembro distinto del autor en user.{id}. Payload: { message, conversation_id, unread_count }.',
    type: 'object',
    required: ['message', 'conversation_id', 'unread_count'],
    properties: [
        new OA\Property(property: 'message', ref: '#/components/schemas/MessageEventPayload'),
        new OA\Property(property: 'conversation_id', type: 'integer', example: 3),
        new OA\Property(property: 'unread_count', type: 'integer', example: 2),
    ]
)]
#[OA\Schema(
    schema: 'Conversation',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 3),
        new OA\Property(property: 'name', type: 'string', nullable: true, example: 'Equipo de soporte'),
        new OA\Property(property: 'is_group', type: 'boolean', example: false),
        new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: null),
        new OA\Property(property: 'created_by', type: 'integer', example: 1),
        new OA\Property(property: 'archived_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time'),
        new OA\Property(
            property: 'participants',
            type: 'array',
            items: new OA\Items(ref: '#/components/schemas/SafeParticipant')
        ),
        new OA\Property(
            property: 'latest_message',
            nullable: true,
            allOf: [new OA\Schema(ref: '#/components/schemas/Message')]
        ),
        new OA\Property(
            property: 'pinned_message',
            nullable: true,
            allOf: [new OA\Schema(ref: '#/components/schemas/Message')],
            description: 'Mensaje fijado de la conversación serializado, o null. No altera unread_count ni last_read_at.'
        ),
        new OA\Property(property: 'unread_count', type: 'integer', example: 0),
    ]
)]
#[OA\Schema(
    schema: 'UserSearchResult',
    description: 'Resultado de búsqueda sin email ni teléfono; avatar_url sólo se incluye cuando se comparte una conversación/grupo actual y es null en los demás casos.',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'avatar_url', type: 'string', nullable: true, example: '/api/users/1/avatar'),
        new OA\Property(property: 'is_online', type: 'boolean'),
    ]
)]
class OpenApi
{
}
