<?php

namespace App\Http\Controllers;

use App\Events\MessageEdited;
use App\Events\MessageRead;
use App\Events\MessageSent;
use App\Events\MessageViewed;
use App\Events\NewMessageNotification;
use App\Jobs\FetchLinkPreview;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\MessageView;
use App\Models\Sticker;
use App\Models\User;
use App\Support\AvatarUrls;
use App\Support\LinkPreviewFetcher;
use App\Support\MediaMimeDetector;
use App\Support\MessagePresenter;
use App\Support\MessageReactions;
use App\Support\ViewToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class ChatController extends Controller
{
    /**
     * Lista las conversaciones del usuario autenticado.
     */
    #[OA\Get(
        path: '/api/conversations',
        summary: 'Listar conversaciones',
        description: 'Devuelve las conversaciones del usuario con participantes, último mensaje, mensaje fijado (o null) y mensajes sin leer. Excluye las conversaciones que el usuario eliminó de su lista (deleted_at propio) y aquéllas sin ningún mensaje visible para él (también se excluyen los mensajes ocultos por deleted_messages); aplica a directas y grupos. unread_count, latest_message y pinned_message no cambian por este filtro.',
        tags: ['Conversaciones'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Conversaciones del usuario',
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: '#/components/schemas/Conversation')
                )
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function conversations()
    {
        $user = Auth::user();
        $conversations = $user->conversations()
            // Sólo la propia marca: otros participantes conservan su chat.
            ->wherePivotNull('deleted_at')
            // Chats vacíos o con todos sus mensajes ocultos por el usuario no
            // aparecen; se resuelve en la misma consulta (sin N+1).
            ->whereExists(function ($query) use ($user) {
                $query->select(DB::raw(1))
                    ->from('messages')
                    ->whereColumn('messages.conversation_id', 'conversations.id')
                    ->whereNotExists(function ($deleted) use ($user) {
                        $deleted->select(DB::raw(1))
                            ->from('deleted_messages')
                            ->whereColumn('deleted_messages.message_id', 'messages.id')
                            ->where('deleted_messages.user_id', $user->id);
                    });
            })
            ->with([
                'participants',
                'latestMessage.user',
                'latestMessage.attachment',
                'latestMessage.sticker',
                'latestMessage.deletedByUsers',
                'latestMessage.replyTo.user',
                'latestMessage.replyTo.deletedByUsers',
                'latestMessage.mentions.user',
                'latestMessage.views',
                'pinnedMessage.message.user',
                'pinnedMessage.message.attachment',
                'pinnedMessage.message.sticker',
                'pinnedMessage.message.deletedByUsers',
                'pinnedMessage.message.replyTo.user',
                'pinnedMessage.message.replyTo.deletedByUsers',
                'pinnedMessage.message.mentions.user',
                'pinnedMessage.message.views',
            ])
            ->withCount(['messages as unread_count' => function ($query) use ($user) {
                $query->where('user_id', '!=', $user->id)
                    ->whereDoesntHave('deletedByUsers', fn ($q) => $q->where('user_id', $user->id))
                    ->where('created_at', '>', function ($q) use ($user) {
                        $q->select('last_read_at')->from('conversation_participants')
                            ->whereColumn('conversation_id', 'conversations.id')->where('user_id', $user->id);
                    });
            }])->orderByDesc(function ($query) {
                $query->select('created_at')->from('messages')->whereColumn('conversation_id', 'conversations.id')->orderByDesc('created_at')->limit(1);
            })->get();

        // Una sola consulta agregada para las reacciones de todos los últimos
        // mensajes y de los mensajes fijados de la lista.
        $latestIds = $conversations->pluck('latestMessage')->filter()->pluck('id')->all();
        $pinnedIds = $conversations->pluck('pinnedMessage')->filter()->pluck('message_id')->all();
        $reactionSummaries = MessageReactions::summariesFor([...$latestIds, ...$pinnedIds], (int) $user->id);

        return response()->json($conversations->map(fn (Conversation $conversation) => [
            'id' => $conversation->id, 'name' => $conversation->name, 'is_group' => $conversation->is_group,
            'avatar_url' => AvatarUrls::forConversation($conversation), 'created_by' => $conversation->created_by,
            'archived_at' => $conversation->archived_at, 'unread_count' => $conversation->unread_count,
            'participants' => $conversation->participants->map(fn (User $participant) => [
                'id' => $participant->id, 'name' => $participant->name, 'avatar_url' => AvatarUrls::forUser($participant),
                'is_online' => $participant->isOnline(), 'role' => $participant->pivot->role,
            ])->values(),
            'latest_message' => $conversation->latestMessage
                ? $this->messageData($conversation->latestMessage, $user->id, $reactionSummaries[$conversation->latestMessage->id] ?? [])
                : null,
            'pinned_message' => $conversation->pinnedMessage?->message
                ? $this->messageData($conversation->pinnedMessage->message, $user->id, $reactionSummaries[$conversation->pinnedMessage->message->id] ?? [])
                : null,
        ]));
    }

    /**
     * Devuelve una página de mensajes visibles de la conversación.
     *
     * Sin parámetros de modo devuelve los últimos `limit` mensajes ordenados
     * por `id` ascendente y actualiza `last_read_at`. Con `before_id`,
     * `after_id` o `from_unread` verdadero entrega la página correspondiente
     * sin marcar lectura. Sólo se permite un modo activo por petición.
     */
    #[OA\Get(
        path: '/api/conversations/{conversationId}/messages',
        summary: 'Listar mensajes',
        description: 'Devuelve mensajes visibles en orden ascendente por `id`. Sin `before_id`, `after_id` ni `from_unread` verdadero retorna los últimos `limit` (máximo 50, por defecto 50), actualiza last_read_at y emite MessageRead (comportamiento legado). Sólo se permite un modo activo por petición: `before_id`, `after_id` o `from_unread` verdadero; combinar dos o más responde 422 con `errors.mode` (from_unread=0/false no activa modo). Con `before_id` retorna hasta `limit` mensajes con id menor al indicado, sin modificar last_read_at; con `after_id` retorna hasta `limit` mensajes con id mayor en orden ascendente, sin modificar last_read_at; ambos cursores responden 404 si el mensaje no existe, no pertenece a la conversación o está oculto para el usuario. Con `from_unread=1`/`true` localiza el primer mensaje visible de otro usuario con created_at mayor que last_read_at (misma definición que unread_count), devuelve hasta `limit` mensajes visibles con id mayor o igual a ese primero en orden ascendente y no modifica last_read_at ni emite MessageRead; si last_read_at es null o no hay no leídos responde 200 con []. Los mensajes view_once se serializan con content "", attachment null, sticker null, link_preview null, view_once true y viewed según el visor; sus citas tienen excerpt "".',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'conversationId',
                in: 'path',
                required: true,
                description: 'ID de la conversación',
                schema: new OA\Schema(type: 'integer', example: 3)
            ),
            new OA\Parameter(
                name: 'before_id',
                in: 'query',
                required: false,
                description: 'ID de mensaje de referencia. Devuelve sólo mensajes anteriores (id menor) y no actualiza last_read_at. Exclusivo con after_id y from_unread verdadero.',
                schema: new OA\Schema(type: 'integer', minimum: 1, example: 120)
            ),
            new OA\Parameter(
                name: 'after_id',
                in: 'query',
                required: false,
                description: 'ID de mensaje de referencia. Devuelve hasta limit mensajes posteriores (id mayor) en orden ascendente, sin actualizar last_read_at; 404 si el cursor no existe, es de otra conversación o está oculto. Exclusivo con before_id y from_unread verdadero.',
                schema: new OA\Schema(type: 'integer', minimum: 1, example: 120)
            ),
            new OA\Parameter(
                name: 'from_unread',
                in: 'query',
                required: false,
                description: 'Modo desde el primer mensaje no leído del usuario: acepta 1/0/true/false (inválido responde 422). Si es verdadero devuelve hasta limit mensajes visibles en orden ascendente desde el primer no leído (created_at > last_read_at de otro usuario) sin actualizar last_read_at ni emitir MessageRead; 200 [] si last_read_at es null o no hay no leídos. false/0 no activa modo. Exclusivo con before_id y after_id.',
                schema: new OA\Schema(type: 'boolean', example: true)
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                required: false,
                description: 'Cantidad máxima de mensajes a devolver (1..50). Por defecto 50.',
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 50, default: 50, example: 50)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mensajes de la conversación en orden ascendente',
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: '#/components/schemas/Message')
                )
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El usuario no participa en la conversación'),
            new OA\Response(response: 404, description: 'Conversación no encontrada, o before_id/after_id inexistente, de otra conversación u oculto para el usuario'),
            new OA\Response(
                response: 422,
                description: 'Parámetros inválidos (limit fuera de 1..50, cursores no enteros o menores que 1, from_unread no booleano) o combinación de dos o más modos activos (before_id, after_id, from_unread verdadero); la combinación se reporta en errors.mode',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function messages(Request $request, $conversationId)
    {
        $validator = Validator::make($request->query(), [
            'before_id' => 'sometimes|integer|min:1',
            'after_id' => 'sometimes|integer|min:1',
            // `from_unread` admite 1/0/true/false (sin distinguir mayúsculas y
            // con trim opcional); cualquier otro valor responde 422.
            'from_unread' => ['sometimes', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_bool($value)) {
                    return;
                }
                if (is_string($value) && in_array(strtolower(trim($value)), ['1', '0', 'true', 'false'], true)) {
                    return;
                }
                $fail('El parámetro from_unread debe ser booleano (1, 0, true o false).');
            }],
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);
        if ($validator->fails()) return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        $data = $validator->validated();
        $limit = (int) ($data['limit'] ?? 50);

        // Normaliza from_unread sólo para decidir el modo; false/0 no cuenta.
        $rawFromUnread = $data['from_unread'] ?? null;
        $fromUnread = $rawFromUnread === true || $rawFromUnread === 1
            || (is_string($rawFromUnread) && in_array(strtolower(trim($rawFromUnread)), ['1', 'true'], true));
        $beforeId = array_key_exists('before_id', $data) ? (int) $data['before_id'] : null;
        $afterId = array_key_exists('after_id', $data) ? (int) $data['after_id'] : null;

        // Un único modo activo por petición: before_id, after_id o from_unread.
        $activeModes = ($beforeId !== null ? 1 : 0) + ($afterId !== null ? 1 : 0) + ($fromUnread ? 1 : 0);
        if ($activeModes > 1) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['mode' => ['Sólo se permite un modo por petición: before_id, after_id o from_unread.']],
            ], 422);
        }

        $user = Auth::user();
        $conversation = Conversation::findOrFail($conversationId);
        if (!$conversation->isMember($user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);

        $visible = Message::where('conversation_id', $conversation->id)
            ->whereDoesntHave('deletedByUsers', fn ($query) => $query->where('user_id', $user->id));

        if ($beforeId !== null) {
            // El cursor debe ser un mensaje de esta conversación y visible para
            // el usuario; de lo contrario no se puede reconstruir la página.
            $cursorVisible = Message::whereKey($beforeId)
                ->where('conversation_id', $conversation->id)
                ->whereDoesntHave('deletedByUsers', fn ($query) => $query->where('user_id', $user->id))
                ->exists();
            if (!$cursorVisible) return response()->json(['message' => 'Mensaje de referencia no encontrado.'], 404);

            // Paginación por cursor de ID: sin solapes ni omisiones y ascendente.
            $messages = $visible
                ->where('id', '<', $beforeId)
                ->with(['user', 'attachment', 'sticker', 'views', 'replyTo.user', 'deletedByUsers', 'replyTo.deletedByUsers', 'mentions.user'])
                ->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        } elseif ($afterId !== null) {
            // Cursor de paginación hacia adelante: misma validación de
            // pertenencia/visibilidad que before_id, sin marcar lectura.
            $cursorVisible = Message::whereKey($afterId)
                ->where('conversation_id', $conversation->id)
                ->whereDoesntHave('deletedByUsers', fn ($query) => $query->where('user_id', $user->id))
                ->exists();
            if (!$cursorVisible) return response()->json(['message' => 'Mensaje de referencia no encontrado.'], 404);

            $messages = $visible
                ->where('id', '>', $afterId)
                ->with(['user', 'attachment', 'sticker', 'views', 'replyTo.user', 'deletedByUsers', 'replyTo.deletedByUsers', 'mentions.user'])
                ->orderBy('id')->limit($limit)->get();
        } elseif ($fromUnread) {
            // Misma marca de lectura que unread_count: created_at > last_read_at.
            $lastReadAt = DB::table('conversation_participants')
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $user->id)
                ->value('last_read_at');
            // Sin marca previa (o sin fila de participante) no hay no leídos.
            if ($lastReadAt === null) {
                return response()->json([]);
            }

            $firstUnreadId = Message::where('conversation_id', $conversation->id)
                ->where('user_id', '!=', $user->id)
                ->whereDoesntHave('deletedByUsers', fn ($query) => $query->where('user_id', $user->id))
                // Misma condición SQL que Conversation::unreadMessagesCount().
                ->where('created_at', '>', function ($query) use ($conversation, $user) {
                    $query->select('last_read_at')
                        ->from('conversation_participants')
                        ->where('conversation_id', $conversation->id)
                        ->where('user_id', $user->id);
                })
                ->orderBy('id')
                ->value('id');
            if ($firstUnreadId === null) {
                return response()->json([]);
            }

            // Incluye propios y ajenos visibles desde el primer no leído,
            // ordenados por id ascendente y limitados; no marca lectura.
            $messages = $visible
                ->where('id', '>=', (int) $firstUnreadId)
                ->with(['user', 'attachment', 'sticker', 'views', 'replyTo.user', 'deletedByUsers', 'replyTo.deletedByUsers', 'mentions.user'])
                ->orderBy('id')->limit($limit)->get();
        } else {
            $this->persistRead($conversation, $user->id);
            // Orden por ID, igual que el cursor `before_id`, para que una
            // `created_at` retroactiva no rompa la continuidad del historial.
            $messages = $visible
                ->with(['user', 'attachment', 'sticker', 'views', 'replyTo.user', 'deletedByUsers', 'replyTo.deletedByUsers', 'mentions.user'])
                ->orderByDesc('id')->limit($limit)->get()->reverse()->values();
        }

        // Agregación en una consulta por página, nunca por mensaje.
        $reactionSummaries = MessageReactions::summariesFor($messages->pluck('id')->all(), (int) $user->id);
        return response()->json($messages->map(fn (Message $message) => $this->messageData(
            $message,
            $user->id,
            $reactionSummaries[$message->id] ?? []
        ))->filter()->values());
    }

    /**
     * Envía un mensaje a la conversación y dispara los eventos de broadcasting.
     */
    #[OA\Post(
        path: '/api/conversations/{conversationId}/messages',
        summary: 'Enviar mensaje',
        description: 'Crea texto JSON, un mensaje multipart con un único adjunto privado de hasta 26,214,400 bytes o un mensaje de sticker con `sticker_id`. `sticker_id` es exclusivo: no se puede combinar con content, caption ni adjunto (422) y el sticker debe pertenecer al emisor (422 si es ajeno); se guarda como type `sticker` con content vacío y `sticker: {id, image_url}` en la serialización. En multipart, caption opcional se almacena como content; JSON conserva { content } para texto. Con `view_once: true` (JSON o multipart) se permite texto (`content`/`caption`), una imagen JPEG/PNG/WebP o ambos; se rechazan otros adjuntos, `sticker_id` o mensaje vacío (422) y se guarda `view_once=true` con type `text` o `image`. Los mensajes view_once nunca exponen content, attachment ni sticker en REST ni eventos (content "", attachment null, sticker null, view_once true); tampoco generan vista previa. Allowlist por extensión y contenido: JPEG, PNG, WebP, MP4, WebM (audio o vídeo), MP3, OGG, WAV, PDF, TXT, CSV, DOCX, XLSX y PPTX; no acepta file_path. Con adjunto, type se deriva del MIME detectado (audio/* → audio) y no del cliente. El servidor NO valida la duración del audio: el tope de 120 s es sólo de UI (D5) y un audio válido dentro de 25 MiB se acepta aunque dure más. Un type audio declarado en JSON sin adjunto responde 422. reply_to_message_id debe ser visible y de la misma conversación. `mentions` opcional sólo en grupos: IDs de miembros actuales distintos del autor, máximo 100, deduplicados; en conversación directa responde 422. `mention_all` booleano opcional (o texto exacto `"true"`/`"1"` → true, `"false"`/`"0"` → false, sin distinguir mayúsculas y con trim opcional; cualquier otro valor → 422 en mention_all); sólo se acepta en grupos y, con true, exige el token completo `@todos` en minúsculas exactas en content/caption (incluido view_once), responde 422 en directa, sticker o sin token, expande en servidor a todos los miembros actuales del grupo excepto el autor combinados/deduplicados con `mentions` (explícitas primero en orden recibido y luego el resto por user_id ascendente) y persiste mention_all=true con las menciones de todos los destinatarios; `mention_all: false` equivale a omitirlo. Si el texto (content o caption) contiene un primer enlace http(s) de hasta 2048 caracteres, se encola tras el commit un job de un solo intento que obtiene metadatos e imagen de forma segura y emite message.preview en conversation.{id}; la respuesta 201 incluye link_preview null hasta que termine el job. Publica message.sent en conversation.{id} y message.new a cada miembro en user.{id}, con datos de usuario saneados, sticker {id,image_url}, menciones {id,name}, mention_all, view_once/viewed/edited_at y unread_count calculado en servidor.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'conversationId',
                in: 'path',
                required: true,
                description: 'ID de la conversación',
                schema: new OA\Schema(type: 'integer', example: 3)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: [
                new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(type: 'object', properties: [
                    new OA\Property(property: 'content', type: 'string', maxLength: 1000, example: 'Hola, ¿cómo estás?', description: 'Texto del mensaje (o vacío/ausente cuando se envía sticker_id).'),
                    new OA\Property(property: 'sticker_id', type: 'integer', minimum: 1, nullable: true, description: 'Sticker propio a enviar. Exclusivo: sin content, caption ni adjunto; responde 422 si se combina o el sticker es ajeno. El servidor guarda type=sticker y content="".'),
                    new OA\Property(property: 'type', type: 'string', enum: ['text', 'image', 'video', 'file', 'audio'], description: 'Sólo sin adjunto ni sticker. `audio` y `sticker` sin archivo/sticker_id responden 422; con adjunto o sticker_id el tipo se deriva en servidor y este campo se ignora.'),
                    new OA\Property(property: 'view_once', type: 'boolean', default: false, description: 'Si es true, envía un mensaje de una sola vez (texto y/o una imagen JPEG/PNG/WebP).'),
                    new OA\Property(property: 'reply_to_message_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'mentions', type: 'array', maxItems: 100, description: 'Opcional. IDs de miembros actuales del grupo a mencionar; se deduplican, no pueden incluir al autor y sólo se aceptan en grupos (en directas responde 422).', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'mention_all', type: 'boolean', default: false, description: 'Opcional. Acepta booleano o texto exacto `"true"`/`"1"` (`true`) y `"false"`/`"0"` (`false`), sin distinguir mayúsculas y con trim opcional; cualquier otro valor responde 422 en mention_all. Sólo en grupos: con true exige el token completo `@todos` en minúsculas exactas en content/caption (incluido view_once) y expande en servidor a todos los miembros actuales del grupo excepto el autor, combinando y deduplicando con mentions; si la expansión supera 100 destinatarios responde 422 en mentions. En directa, sticker o sin token responde 422 en mention_all.'),
                ])),
                new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', properties: [
                    new OA\Property(property: 'attachment', type: 'string', format: 'binary'),
                    new OA\Property(property: 'sticker_id', type: 'integer', minimum: 1, nullable: true, description: 'Sticker propio a enviar; exclusivo y sin adjunto ni caption.'),
                    new OA\Property(property: 'caption', type: 'string', maxLength: 1000, nullable: true, description: 'Texto opcional del mensaje.'),
                    new OA\Property(property: 'view_once', type: 'boolean', default: false, description: 'Si es true, envía un mensaje de una sola vez (texto y/o una imagen JPEG/PNG/WebP).'),
                    new OA\Property(property: 'reply_to_message_id', type: 'integer', nullable: true),
                    new OA\Property(property: 'mentions', type: 'array', maxItems: 100, description: 'Opcional. IDs de miembros actuales del grupo a mencionar; se deduplican, no pueden incluir al autor y sólo se aceptan en grupos (en directas responde 422).', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'mention_all', type: 'boolean', default: false, description: 'Opcional. Acepta booleano o texto exacto `"true"`/`"1"` (`true`) y `"false"`/`"0"` (`false`), sin distinguir mayúsculas y con trim opcional; cualquier otro valor responde 422 en mention_all. Sólo en grupos: con true exige el token completo `@todos` en minúsculas exactas en caption (incluido view_once) y expande a todos los miembros actuales excepto el autor; en directa, sticker o sin token responde 422 en mention_all. La expansión resultante se rechaza con 422 en mentions si supera 100 destinatarios.'),
                ])),
            ]
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Mensaje creado',
                content: new OA\JsonContent(ref: '#/components/schemas/Message')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El usuario no participa en la conversación'),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos; incluye menciones inválidas, no miembros, autor, más de 100, menciones en conversación directa, mention_all no booleano, en conversación directa, en sticker o con mention_all=true sin token @todos válido, sticker_id combinado con texto/adjunto o sticker ajeno/inexistente, o view_once vacío, con sticker u otro adjunto distinto de imagen',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function sendMessage(Request $request, $conversationId)
    {
        $hasAttachment = $request->hasFile('attachment');
        // En multipart `view_once` llega como texto ("true"/"1"); se normaliza a
        // booleano antes de validar (un valor inválido queda null y falla `boolean`).
        if ($request->exists('view_once') && !is_bool($request->input('view_once'))) {
            $request->merge([
                'view_once' => filter_var($request->input('view_once'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            ]);
        }
        $isViewOnce = $request->boolean('view_once');
        // `mention_all` sólo admite booleanos reales o texto exacto
        // "true"/"1"/"false"/"0" (sin distinguir mayúsculas y con trim
        // opcional). Cualquier otro valor queda null y falla `boolean` con 422
        // en mention_all.
        if ($request->exists('mention_all')) {
            $rawMentionAll = $request->input('mention_all');
            if (is_bool($rawMentionAll)) {
                $normalizedMentionAll = $rawMentionAll;
            } elseif (is_string($rawMentionAll)) {
                $normalizedMentionAll = match (strtolower(trim($rawMentionAll))) {
                    'true', '1' => true,
                    'false', '0' => false,
                    default => null,
                };
            } else {
                $normalizedMentionAll = null;
            }
            $request->merge(['mention_all' => $normalizedMentionAll]);
        }
        $isMentionAll = $request->boolean('mention_all');
        // `sticker_id` es exclusivo: no se combina con content, caption ni adjunto.
        $hasSticker = $request->exists('sticker_id')
            && $request->input('sticker_id') !== null
            && $request->input('sticker_id') !== '';
        $validator = Validator::make($request->all(), [
            'sticker_id' => 'sometimes|nullable|integer|min:1',
            'view_once' => 'sometimes|boolean',
            'mention_all' => 'sometimes|boolean',
            // Los mensajes view_once admiten content o caption indistintamente;
            // el resto conserva las reglas previas de exclusividad.
            'content' => $hasSticker || ($hasAttachment && !$isViewOnce) ? 'prohibited' : 'nullable|string|max:1000',
            'caption' => $hasSticker ? 'prohibited' : (($hasAttachment || $isViewOnce) ? 'sometimes|nullable|string|max:1000' : 'prohibited'),
            'type' => 'sometimes|in:text,image,video,file,audio,sticker',
            'file_path' => 'prohibited',
            'reply_to_message_id' => 'sometimes|nullable|integer|exists:messages,id',
            'mentions' => 'sometimes|array|max:100',
            'mentions.*' => 'integer',
            'attachment' => $hasSticker ? 'prohibited' : 'sometimes|file|max:25600',
        ]);
        if ($validator->fails()) return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        $data = $validator->validated();
        // view_once no admite stickers.
        if ($isViewOnce && $hasSticker) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['view_once' => ['Un mensaje de una sola vez no puede incluir un sticker.']],
            ], 422);
        }
        // Exclusividad defensiva por si el cliente envía texto vacío o archivos extra.
        if ($hasSticker) {
            foreach (['content', 'caption'] as $field) {
                if (isset($data[$field]) && is_string($data[$field]) && trim($data[$field]) !== '') {
                    return response()->json([
                        'message' => 'Error de validación',
                        'errors' => ['sticker_id' => ['Un sticker no se puede combinar con texto ni adjuntos.']],
                    ], 422);
                }
            }
            if (count($request->allFiles()) > 0) {
                return response()->json([
                    'message' => 'Error de validación',
                    'errors' => ['sticker_id' => ['Un sticker no se puede combinar con texto ni adjuntos.']],
                ], 422);
            }
        }
        // El adjunto usa caption opcional; los mensajes JSON mantienen content;
        // los view_once aceptan texto en content o caption; sticker queda vacío.
        if ($hasSticker) {
            $text = '';
        } elseif ($isViewOnce) {
            $rawText = $hasAttachment
                ? ($data['caption'] ?? $data['content'] ?? '')
                : ($data['content'] ?? $data['caption'] ?? '');
            $text = trim((string) $rawText);
        } else {
            $text = trim((string) ($hasAttachment ? ($data['caption'] ?? '') : ($data['content'] ?? '')));
        }
        if (!$hasSticker && !$hasAttachment && $text === '') {
            return response()->json(['message' => 'Error de validación', 'errors' => ['content' => ['El mensaje no puede estar vacío.']]], 422);
        }
        // Un audio sin archivo no tiene contenido que reproducir; con adjunto el
        // tipo se deriva del MIME detectado y el valor enviado se ignora.
        if (!$hasSticker && !$hasAttachment && ($data['type'] ?? null) === 'audio') {
            return response()->json(['message' => 'Error de validación', 'errors' => ['type' => ['Un mensaje de audio requiere un adjunto de audio.']]], 422);
        }
        if (!$hasSticker && !$hasAttachment && ($data['type'] ?? null) === 'sticker') {
            return response()->json(['message' => 'Error de validación', 'errors' => ['type' => ['Un mensaje de sticker requiere sticker_id.']]], 422);
        }
        if (count($request->allFiles()) > 1 || (count($request->allFiles()) === 1 && !$request->hasFile('attachment'))) {
            return response()->json(['message' => 'Sólo se permite un adjunto por mensaje.', 'errors' => ['attachment' => ['Adjunto no válido.']]], 422);
        }

        $user = Auth::user();
        $conversation = Conversation::findOrFail($conversationId);
        if (!$conversation->isMember($user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        if ($conversation->is_group && $conversation->archived_at) return response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403);

        // La mención global sólo existe en grupos y exige el token @todos
        // completo (minúsculas exactas) en el texto resultante; un sticker no
        // tiene texto y por tanto nunca puede llevar mention_all.
        if ($isMentionAll) {
            if (!$conversation->is_group) {
                return response()->json([
                    'message' => 'Error de validación',
                    'errors' => ['mention_all' => ['Las menciones globales sólo están disponibles en conversaciones de grupo.']],
                ], 422);
            }
            if ($hasSticker || !$this->hasTodosToken($text)) {
                return response()->json([
                    'message' => 'Error de validación',
                    'errors' => ['mention_all' => ['El mensaje debe incluir @todos para avisar a todo el grupo.']],
                ], 422);
            }
        }

        $sticker = null;
        if ($hasSticker) {
            $sticker = Sticker::whereKey((int) $data['sticker_id'])
                ->where('user_id', $user->id)
                ->first();
            if (!$sticker) {
                return response()->json([
                    'message' => 'Error de validación',
                    'errors' => ['sticker_id' => ['El sticker no existe o no te pertenece.']],
                ], 422);
            }
        }

        // Menciones: sólo grupos, a miembros actuales distintos del autor y sin
        // duplicados. Se revalidan dentro de la transacción antes de insertar.
        $mentionIds = array_values(array_unique(array_map('intval', $data['mentions'] ?? [])));
        if ($mentionError = $this->validateMentions($conversation, (int) $user->id, $mentionIds)) {
            return $mentionError;
        }

        $reply = null;
        if (!empty($data['reply_to_message_id'])) {
            $reply = Message::whereKey($data['reply_to_message_id'])->where('conversation_id', $conversation->id)
                ->whereDoesntHave('deletedByUsers', fn ($query) => $query->where('user_id', $user->id))->first();
            if (!$reply) return response()->json(['message' => 'El mensaje citado no está disponible en esta conversación.', 'errors' => ['reply_to_message_id' => ['Referencia no válida.']]], 422);
        }

        $file = $request->file('attachment');
        $attachment = $file ? $this->validatedAttachment($file) : null;
        if ($file && $attachment instanceof \Illuminate\Http\JsonResponse) return $attachment;
        // view_once sólo admite una imagen JPEG, PNG o WebP (validada por contenido).
        if ($isViewOnce && $attachment && !in_array($attachment['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['attachment' => ['Los mensajes de una sola vez sólo admiten una imagen JPEG, PNG o WebP.']],
            ], 422);
        }
        $key = null;
        try {
            $result = DB::transaction(function () use ($data, $text, $file, $attachment, $conversation, $user, $mentionIds, $sticker, $isViewOnce, $isMentionAll, &$key) {
                // La conversación se bloquea para que la validación de
                // membresía y la inserción ocurran sobre el mismo estado.
                $lockedConversation = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
                if (!$lockedConversation) {
                    return ['response' => response()->json(['message' => 'Conversación no encontrada.'], 404)];
                }
                // Evita un 500 por FK si el autor fue borrado mientras enviaba.
                if (!User::whereKey($user->id)->lockForUpdate()->first()) {
                    return ['response' => response()->json(['message' => 'No tienes acceso a esta conversación.'], 403)];
                }
                if (!$lockedConversation->isMember((int) $user->id)) {
                    return ['response' => response()->json(['message' => 'No tienes acceso a esta conversación.'], 403)];
                }
                if ($lockedConversation->is_group && $lockedConversation->archived_at) {
                    return ['response' => response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403)];
                }
                // Revalida propiedad del sticker y bloquea la fila frente a un borrado concurrente.
                $lockedSticker = null;
                if ($sticker) {
                    $lockedSticker = Sticker::whereKey($sticker->id)->where('user_id', $user->id)->lockForUpdate()->first();
                    if (!$lockedSticker) {
                        return ['response' => response()->json([
                            'message' => 'Error de validación',
                            'errors' => ['sticker_id' => ['El sticker no existe o no te pertenece.']],
                        ], 422)];
                    }
                }
                // Revalidación transaccional: un miembro pudo salir o ser
                // borrado entre la validación inicial y la inserción.
                if ($mentionError = $this->validateMentions($lockedConversation, (int) $user->id, $mentionIds, true)) {
                    return ['response' => $mentionError];
                }
                // Con mention_all el servidor expande a todos los miembros
                // actuales del grupo menos el autor, con lock de membresía, y
                // combina/deduplica con las menciones explícitas (primero las
                // explícitas en orden recibido; después el resto por user_id).
                $recipientIds = $mentionIds;
                if ($isMentionAll) {
                    $memberIds = DB::table('conversation_participants')
                        ->where('conversation_id', $lockedConversation->id)
                        ->orderBy('user_id')
                        ->lockForUpdate()
                        ->pluck('user_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                    foreach ($memberIds as $memberId) {
                        if ($memberId === (int) $user->id) {
                            continue;
                        }
                        if (!in_array($memberId, $recipientIds, true)) {
                            $recipientIds[] = $memberId;
                        }
                    }
                    // Límite defensivo tras expandir: un grupo manipulado en BD
                    // podría superar los 100 destinatarios aunque la API no lo permita.
                    if (count($recipientIds) > 100) {
                        return ['response' => response()->json([
                            'message' => 'Error de validación',
                            'errors' => ['mentions' => ['No se pueden mencionar más de 100 personas.']],
                        ], 422)];
                    }
                    // Revalida el conjunto expandido dentro de la transacción.
                    if ($mentionError = $this->validateMentions($lockedConversation, (int) $user->id, $recipientIds, true)) {
                        return ['response' => $mentionError];
                    }
                }

                $messageType = $lockedSticker
                    ? 'sticker'
                    : ($isViewOnce
                        ? ($file ? 'image' : 'text')
                        : ($file
                            ? (str_starts_with($attachment['mime'], 'image/') ? 'image'
                                : (str_starts_with($attachment['mime'], 'video/') ? 'video'
                                    : (str_starts_with($attachment['mime'], 'audio/') ? 'audio' : 'file')))
                            : ($data['type'] ?? 'text')));
                $message = Message::create([
                    'conversation_id' => $lockedConversation->id, 'user_id' => $user->id,
                    'content' => $text, 'type' => $messageType,
                    'reply_to_message_id' => $data['reply_to_message_id'] ?? null,
                    'sticker_id' => $lockedSticker?->id,
                    'view_once' => $isViewOnce,
                    'mention_all' => $isMentionAll,
                ]);
                if ($file) {
                    $key = 'message-attachments/'.Str::uuid().'.'.$attachment['extension'];
                    if (!Storage::disk('local')->putFileAs('message-attachments', $file, basename($key))) throw new \RuntimeException('No se pudo guardar el archivo.');
                    $message->attachment()->create([
                        'original_name' => $attachment['name'], 'mime_type' => $attachment['mime'],
                        'size_bytes' => $attachment['size'], 'storage_key' => $key,
                    ]);
                }
                // Las menciones se guardan en la misma transacción que el mensaje.
                foreach ($recipientIds as $mentionedId) {
                    $message->mentions()->create(['user_id' => $mentionedId]);
                }
                // Un mensaje nuevo (texto o adjunto) restaura la conversación en
                // la lista de todos los participantes que la habían eliminado;
                // no se alteran last_read_at ni contadores.
                DB::table('conversation_participants')
                    ->where('conversation_id', $lockedConversation->id)
                    ->whereNotNull('deleted_at')
                    ->update(['deleted_at' => null]);
                return ['message' => $message];
            });
        } catch (\Throwable $exception) {
            if ($key) Storage::disk('local')->delete($key);
            return response()->json(['message' => 'No se pudo guardar el mensaje.'], 500);
        }

        if (isset($result['response'])) return $result['response'];
        $message = $result['message'];
        $message->load(['user', 'attachment', 'sticker', 'views', 'replyTo.user', 'replyTo.deletedByUsers', 'mentions.user']);
        event(new MessageSent($message));
        foreach ($conversation->participants()->where('users.id', '!=', $user->id)->get() as $participant) {
            broadcast(new NewMessageNotification($message, $participant->id));
        }

        // La vista previa se obtiene en segundo plano después del commit; un
        // fallo al encolar no invalida el mensaje ya guardado. Un mensaje de
        // una sola vez nunca genera vista previa para no filtrar su contenido.
        $previewUrl = $isViewOnce ? null : LinkPreviewFetcher::extractFirstUrl($text);
        if ($previewUrl !== null) {
            try {
                FetchLinkPreview::dispatch((int) $message->id, $previewUrl)->afterCommit();
            } catch (\Throwable $exception) {
                Log::warning('No se pudo encolar la vista previa del mensaje.', [
                    'message_id' => $message->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return response()->json($this->messageData($message, $user->id, []), 201);
    }

    /**
     * Crea una conversación directa o un grupo, reutilizando una existente si aplica.
     */
    #[OA\Post(
        path: '/api/conversations',
        summary: 'Crear conversación',
        description: 'Crea un chat directo o un grupo. Si la conversación directa o el grupo ya existen, devuelve la existente.',
        tags: ['Conversaciones'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['user_ids'],
                properties: [
                    new OA\Property(
                        property: 'user_ids',
                        type: 'array',
                        items: new OA\Items(type: 'integer'),
                        example: [2]
                    ),
                    new OA\Property(property: 'name', type: 'string', maxLength: 255, nullable: true, example: 'Equipo de soporte'),
                    new OA\Property(property: 'is_group', type: 'boolean', example: false),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Conversación existente reutilizada',
                content: new OA\JsonContent(ref: '#/components/schemas/Conversation')
            ),
            new OA\Response(
                response: 201,
                description: 'Conversación creada',
                content: new OA\JsonContent(ref: '#/components/schemas/Conversation')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
            new OA\Response(response: 500, description: 'No se pudo crear la conversación'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function createConversation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_ids' => 'required|array|min:1', 'user_ids.*' => 'required|integer|exists:users,id',
            // `nullable` evita que ConvertEmptyStringsToNull convierta "" en null y rompa la regla string
            // en conversaciones directas, donde el nombre no es obligatorio.
            'name' => 'nullable|required_if:is_group,true|string|max:255', 'is_group' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        $user = Auth::user();
        $isGroup = (bool) $request->boolean('is_group');
        $memberIds = array_values(array_unique(array_map('intval', $request->input('user_ids'))));
        if ($isGroup) {
            $memberIds = array_values(array_diff($memberIds, [$user->id]));
            if (!$memberIds) return response()->json(['message' => 'El grupo requiere al menos otra persona.', 'errors' => ['user_ids' => ['Selecciona al menos otra persona.']]], 422);
            if (count($memberIds) + 1 > 100) return response()->json(['message' => 'El grupo admite como máximo 100 participantes.', 'errors' => ['user_ids' => ['Se supera el límite de participantes.']]], 422);
            $conversation = DB::transaction(function () use ($request, $user, $memberIds) {
                $conversation = Conversation::create(['name' => $request->input('name'), 'is_group' => true, 'created_by' => $user->id]);
                $conversation->participants()->attach($user->id, ['role' => 'creator']);
                foreach ($memberIds as $id) $conversation->participants()->attach($id, ['role' => 'member']);
                return $conversation;
            });
        } else {
            $memberIds = array_values(array_unique([...$memberIds, $user->id]));
            if (count($memberIds) !== 2) return response()->json(['message' => 'La conversación directa requiere exactamente otra persona.', 'errors' => ['user_ids' => ['Participantes no válidos.']]], 422);
            $otherId = (int) current(array_filter($memberIds, fn ($id) => $id !== $user->id));
            $existingId = DB::table('conversation_participants as cp')
                ->join('conversations as c', 'c.id', '=', 'cp.conversation_id')
                ->where('c.is_group', false)->whereIn('cp.user_id', [$user->id, $otherId])
                ->groupBy('cp.conversation_id')->havingRaw('COUNT(DISTINCT cp.user_id) = 2')->havingRaw('COUNT(*) = 2')
                ->value('cp.conversation_id');
            $existing = $existingId ? Conversation::find($existingId) : null;
            if ($existing) return response()->json($this->conversationData($existing), 200);
            $conversation = DB::transaction(function () use ($user, $memberIds) {
                $conversation = Conversation::create(['is_group' => false, 'created_by' => $user->id]);
                $conversation->participants()->attach($memberIds);
                return $conversation;
            });
        }
        return response()->json($this->conversationData($conversation), 201);
    }

    /**
     * Elimina la conversación sólo de la lista del usuario autenticado.
     */
    #[OA\Delete(
        path: '/api/conversations/{conversationId}',
        summary: 'Eliminar conversación de mi lista',
        description: 'Marca la conversación como eliminada sólo para el usuario autenticado (deleted_at en su fila de conversation_participants). No borra mensajes ni afecta a otros participantes, y es idempotente (204). Permitido también en grupos archivados. Un mensaje nuevo restaura el chat para todos los que lo habían eliminado.',
        tags: ['Conversaciones'],
        parameters: [
            new OA\Parameter(
                name: 'conversationId',
                in: 'path',
                required: true,
                description: 'ID de la conversación',
                schema: new OA\Schema(type: 'integer', example: 3)
            ),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Conversación eliminada de la lista del usuario; idempotente y sin contenido'),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El usuario no participa en la conversación'),
            new OA\Response(response: 404, description: 'Conversación no encontrada'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function deleteConversation(int $conversationId)
    {
        $user = Auth::user();
        $conversation = Conversation::findOrFail($conversationId);
        if (!$conversation->isMember($user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);

        // Sólo se toca la fila del usuario autenticado y se conserva la marca
        // original si ya estaba eliminada, para que repetir la acción sea seguro.
        DB::table('conversation_participants')
            ->where('conversation_id', $conversation->id)
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->update(['deleted_at' => now()]);

        return response()->noContent();
    }

    private function conversationData(Conversation $conversation): array
    {
        $conversation->load([
            'participants',
            'latestMessage.user',
            'latestMessage.attachment',
            'latestMessage.sticker',
            'latestMessage.deletedByUsers',
            'latestMessage.replyTo.user',
            'latestMessage.replyTo.deletedByUsers',
            'latestMessage.mentions.user',
            'latestMessage.views',
            'pinnedMessage.message.user',
            'pinnedMessage.message.attachment',
            'pinnedMessage.message.sticker',
            'pinnedMessage.message.deletedByUsers',
            'pinnedMessage.message.replyTo.user',
            'pinnedMessage.message.replyTo.deletedByUsers',
            'pinnedMessage.message.mentions.user',
            'pinnedMessage.message.views',
        ]);
        $viewerId = (int) Auth::id();
        $latestSummaries = MessageReactions::summariesFor(array_values(array_filter([
            $conversation->latestMessage?->id,
            $conversation->pinnedMessage?->message_id,
        ])), $viewerId);
        return [
            'id' => $conversation->id, 'name' => $conversation->name, 'is_group' => $conversation->is_group,
            'avatar_url' => AvatarUrls::forConversation($conversation), 'created_by' => $conversation->created_by,
            'archived_at' => $conversation->archived_at,
            'participants' => $conversation->participants->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'avatar_url' => AvatarUrls::forUser($u),
                'is_online' => $u->isOnline(), 'role' => $u->pivot->role,
            ])->values(),
            'latest_message' => $conversation->latestMessage
                ? $this->messageData($conversation->latestMessage, $viewerId, $latestSummaries[$conversation->latestMessage->id] ?? [])
                : null,
            'pinned_message' => $conversation->pinnedMessage?->message
                ? $this->messageData($conversation->pinnedMessage->message, $viewerId, $latestSummaries[$conversation->pinnedMessage->message->id] ?? [])
                : null,
        ];
    }
    public function findExistingConversation(array $userIds)
    {
        $conversationId = ConversationParticipant::select("conversation_id")
            ->whereIn("user_id", $userIds)
            ->groupBy("conversation_id")
            ->havingRaw("COUNT(DISTINCT user_id) = ?", [count($userIds)]) // mismos usuarios
            ->pluck("conversation_id");

        if ($conversationId->isEmpty()) {
            return null; // No existe aún
        }

        // Verificamos que no tenga usuarios extra
        $exactConversation = ConversationParticipant::select("conversation_id")
            ->whereIn("conversation_id", $conversationId)
            ->groupBy("conversation_id")
            ->havingRaw("COUNT(user_id) = ?", [count($userIds)])
            ->first();

        return $exactConversation ? $exactConversation->conversation_id : null;
    }
    /**
     * Busca usuarios por nombre o correo, excluyendo al autenticado.
     */
    #[OA\Get(
        path: '/api/users/search',
        summary: 'Buscar usuarios',
        description: 'Busca hasta 10 usuarios por nombre o correo, excluye al autenticado y sólo devuelve id, nombre, avatar y presencia; avatar_url es null sin conversación/grupo compartido y apunta al GET autenticado si existe relación vigente. No incluye email ni teléfono.',
        tags: ['Usuarios'],
        parameters: [
            new OA\Parameter(
                name: 'query',
                in: 'query',
                required: true,
                description: 'Texto a buscar en nombre o correo',
                schema: new OA\Schema(type: 'string', maxLength: 255, example: 'ana')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Usuarios encontrados',
                content: new OA\JsonContent(
                    type: 'array',
                    items: new OA\Items(ref: '#/components/schemas/UserSearchResult')
                )
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(
                response: 422,
                description: 'Falta el parámetro query',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function searchUsers(Request $request)
    {
        $validator = Validator::make($request->all(), ['query' => 'required|string|max:255']);
        if ($validator->fails()) return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        $authUser = Auth::user();
        $term = '%'.mb_strtolower($request->input('query')).'%';
        $users = User::query()->where(function ($q) use ($term) {
            $q->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(email) LIKE ?', [$term]);
        })->where('id', '!=', $authUser->id)->orderBy('name')->limit(10)->get(['id', 'name', 'avatar']);
        return response()->json($users->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $this->sharesConversationWith($user, (int) $authUser->id) ? AvatarUrls::forUser($user) : null,
            'is_online' => $user->isOnline(),
        ]));
    }

    private function sharesConversationWith(User $target, int $viewerId): bool
    {
        return Conversation::query()
            ->whereHas('participants', fn ($query) => $query->whereKey($target->id))
            ->whereHas('participants', fn ($query) => $query->whereKey($viewerId))
            ->exists();
    }

    /**
     * Oculta un mensaje solo para el usuario autenticado (borrado lógico).
     */
    #[OA\Delete(
        path: '/api/messages/{messageId}',
        summary: 'Eliminar mensaje',
        description: 'Marca el mensaje como eliminado para el usuario autenticado. No borra el mensaje de otros participantes.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'messageId',
                in: 'path',
                required: true,
                description: 'ID del mensaje',
                schema: new OA\Schema(type: 'integer', example: 10)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mensaje eliminado para el usuario',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El mensaje pertenece a otro usuario'),
            new OA\Response(response: 404, description: 'Mensaje no encontrado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function deleteMessage($messageId)
    {
        $user = Auth::user();
        $message = Message::with('conversation')->findOrFail($messageId);
        if (!$message->conversation->isMember($user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        if ((int) $message->user_id !== (int) $user->id) return response()->json(['message' => 'Sólo puedes ocultar tus propios mensajes.'], 403);
        $message->deletedByUsers()->syncWithoutDetaching([$user->id]);
        return response()->json(['message' => 'Mensaje ocultado para este usuario.']);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/read', summary: 'Confirmar lectura', description: 'Actualiza last_read_at y emite message.read en el canal privado user.{user_id} únicamente del usuario que leyó; evento: {conversation_id, user_id, unread_count} calculado en servidor.', tags: ['Mensajes'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Lectura confirmada; el mismo payload se emite como message.read en el canal privado del usuario.', content: new OA\JsonContent(ref: '#/components/schemas/MessageReadEvent')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'No miembro')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function markRead(int $conversationId)
    {
        $user = Auth::user();
        $conversation = Conversation::findOrFail($conversationId);
        if (!$conversation->isMember($user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        return response()->json($this->persistRead($conversation, $user->id));
    }

    /**
     * Edita el contenido de un mensaje de texto propio dentro de los 5 minutos
     * posteriores a su creación. Sólo autor, mensaje no view_once, no oculto y
     * grupo no archivado.
     */
    #[OA\Patch(
        path: '/api/messages/{messageId}',
        summary: 'Editar mensaje',
        description: 'Edita el contenido de un mensaje propio de texto dentro de los 5 minutos posteriores a su creación (created_at del servidor). Sólo el autor; no aplica a mensajes view_once, con adjunto/sticker u ocultos; en grupo archivado responde 403. Actualiza content y edited_at y emite message.edited en conversation.{id} después del commit.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'messageId',
                in: 'path',
                required: true,
                description: 'ID del mensaje',
                schema: new OA\Schema(type: 'integer', example: 10)
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['content'],
                properties: [
                    new OA\Property(property: 'content', type: 'string', minLength: 1, maxLength: 1000, example: 'Texto corregido'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Mensaje editado serializado',
                content: new OA\JsonContent(ref: '#/components/schemas/Message')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No autor, no miembro o grupo archivado'),
            new OA\Response(response: 404, description: 'Mensaje inexistente u oculto para el usuario'),
            new OA\Response(response: 422, description: 'Contenido inválido, fuera de plazo, mensaje no de texto o view_once', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function editMessage(Request $request, int $messageId)
    {
        $user = Auth::user();
        $message = Message::with(['conversation', 'user', 'attachment', 'sticker', 'views'])->find($messageId);
        if (!$message) return response()->json(['message' => 'Mensaje no encontrado.'], 404);
        if (MessagePresenter::hiddenFor($message, (int) $user->id)) return response()->json(['message' => 'Mensaje no encontrado.'], 404);
        if (!$message->conversation || !$message->conversation->isMember((int) $user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        if ((int) $message->user_id !== (int) $user->id) return response()->json(['message' => 'Sólo puedes editar tus propios mensajes.'], 403);
        if ($message->conversation->is_group && $message->conversation->archived_at) return response()->json(['message' => 'El grupo está archivado en modo lectura.'], 403);
        if ($message->view_once) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['message' => ['Los mensajes de una sola vez no se pueden editar.']],
            ], 422);
        }
        if ($message->type !== 'text') {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['message' => ['Sólo se pueden editar mensajes de texto.']],
            ], 422);
        }
        if (now()->greaterThan($message->created_at->copy()->addMinutes(5))) {
            return response()->json([
                'message' => 'El plazo para editar el mensaje ha expirado.',
                'errors' => ['content' => ['Sólo puedes editar un mensaje dentro de los 5 minutos posteriores a su envío.']],
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'content' => 'required|string|min:1|max:1000',
        ]);
        if ($validator->fails()) return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        $content = trim((string) $validator->validated()['content']);
        if ($content === '') {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['content' => ['El mensaje no puede estar vacío.']],
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($message, $content) {
                $lockedMessage = Message::whereKey($message->id)->lockForUpdate()->first();
                if (!$lockedMessage) {
                    return response()->json(['message' => 'Mensaje no encontrado.'], 404);
                }
                // Revalida el plazo con la fila bloqueada para evitar carreras.
                if ($lockedMessage->created_at->copy()->addMinutes(5)->lt(now())) {
                    return response()->json([
                        'message' => 'El plazo para editar el mensaje ha expirado.',
                        'errors' => ['content' => ['Sólo puedes editar un mensaje dentro de los 5 minutos posteriores a su envío.']],
                    ], 422);
                }
                $lockedMessage->update(['content' => $content, 'edited_at' => now()]);
                return $lockedMessage;
            });
        } catch (\Throwable $exception) {
            return response()->json(['message' => 'No se pudo editar el mensaje.'], 500);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) return $result;
        // Recarga desde la base para que edited_at tenga la misma precisión
        // (segundos) que luego devuelven REST y message.edited.
        $message = Message::with(['user', 'attachment', 'sticker', 'views', 'deletedByUsers', 'replyTo.user', 'replyTo.deletedByUsers', 'mentions.user'])
            ->find($result->id);
        if (!$message) return response()->json(['message' => 'No se pudo editar el mensaje.'], 500);
        $editedAt = $message->edited_at->toISOString();

        try {
            event(new MessageEdited((int) $message->conversation_id, (int) $message->id, (string) $message->content, $editedAt));
        } catch (\Throwable $exception) {
            Log::warning('No se pudo emitir el evento de edición.', [
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        }

        $reactions = MessageReactions::summariesFor([$message->id], (int) $user->id)[$message->id] ?? [];
        return response()->json($this->messageData($message, (int) $user->id, $reactions));
    }

    /**
     * Revela una única vez el contenido de un mensaje view_once a un destinatario
     * miembro. Inserta la vista en transacción con lock y devuelve el token
     * firmado para descargar el adjunto si existe.
     */
    #[OA\Post(
        path: '/api/messages/{messageId}/view',
        summary: 'Ver mensaje de una sola vez',
        description: 'Marca como visto un mensaje view_once para el usuario autenticado y devuelve una única vez { content, attachment }. Requiere membresía; el autor responde 403; un mensaje no view_once o ya visto responde 422. Si hay adjunto, devuelve un view_token firmado (HMAC con APP_KEY) que vincula mensaje, usuario y expiración (~120 s) para GET /api/messages/{messageId}/attachment. Emite message.viewed en conversation.{id} sin identidad del lector.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'messageId',
                in: 'path',
                required: true,
                description: 'ID del mensaje',
                schema: new OA\Schema(type: 'integer', example: 10)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Contenido revelado una sola vez',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageViewResponse')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro o autor del mensaje'),
            new OA\Response(response: 404, description: 'Mensaje inexistente u oculto'),
            new OA\Response(response: 422, description: 'Mensaje no view_once o ya visto', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function viewMessage(int $messageId)
    {
        $user = Auth::user();
        $message = Message::with(['conversation', 'attachment'])->find($messageId);
        if (!$message) return response()->json(['message' => 'Mensaje no encontrado.'], 404);
        if (!$message->conversation || !$message->conversation->isMember((int) $user->id)) return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        if ((int) $message->user_id === (int) $user->id) return response()->json(['message' => 'El autor no puede ver un mensaje de una sola vez.'], 403);
        if (MessagePresenter::hiddenFor($message, (int) $user->id)) return response()->json(['message' => 'Mensaje no encontrado.'], 404);
        if (!$message->view_once) {
            return response()->json([
                'message' => 'Error de validación',
                'errors' => ['message' => ['El mensaje no es de una sola vez.']],
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($message, $user) {
                // Bloquea el mensaje para serializar dos /view concurrentes.
                $locked = Message::whereKey($message->id)->lockForUpdate()->first();
                if (!$locked) {
                    return ['response' => response()->json(['message' => 'Mensaje no encontrado.'], 404)];
                }
                if (!$locked->view_once) {
                    return ['response' => response()->json([
                        'message' => 'Error de validación',
                        'errors' => ['message' => ['El mensaje no es de una sola vez.']],
                    ], 422)];
                }
                if (MessageView::where('message_id', $locked->id)->where('user_id', $user->id)->exists()) {
                    return ['response' => response()->json(['message' => 'Este mensaje ya fue visto.'], 422)];
                }

                MessageView::create([
                    'message_id' => $locked->id,
                    'user_id' => $user->id,
                    'viewed_at' => now(),
                ]);

                $locked->load('attachment');
                $attachment = null;
                if ($locked->attachment) {
                    $attachment = [
                        'name' => $locked->attachment->original_name,
                        'mime_type' => $locked->attachment->mime_type,
                        'size_bytes' => $locked->attachment->size_bytes,
                        'view_token' => ViewToken::issue((int) $locked->id, (int) $user->id),
                    ];
                }

                return [
                    'content' => (string) $locked->content,
                    'attachment' => $attachment,
                ];
            });
        } catch (\Illuminate\Database\QueryException $exception) {
            // La clave única evita duplicados incluso ante carreras externas.
            if (MessageView::where('message_id', $message->id)->where('user_id', $user->id)->exists()) {
                return response()->json(['message' => 'Este mensaje ya fue visto.'], 422);
            }
            return response()->json(['message' => 'No se pudo marcar el mensaje como visto.'], 500);
        } catch (\Throwable $exception) {
            return response()->json(['message' => 'No se pudo marcar el mensaje como visto.'], 500);
        }

        if (isset($result['response'])) return $result['response'];

        try {
            event(new MessageViewed((int) $message->conversation_id, (int) $message->id));
        } catch (\Throwable $exception) {
            Log::warning('No se pudo emitir el evento de vista única.', [
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        }

        return response()->json([
            'content' => $result['content'],
            'attachment' => $result['attachment'],
        ]);
    }

    #[OA\Get(
        path: '/api/messages/{messageId}/attachment',
        summary: 'Descargar adjunto privado',
        description: 'Descarga un adjunto privado requiriendo sesión y membresía. Para mensajes view_once el autor responde 403 y se exige un view_token válido (HMAC, vigente ~120 s) emitido por POST /api/messages/{messageId}/view para ese mensaje y usuario; si falta, es inválido o expiró responde 403. El resto de mensajes funciona igual que antes.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(name: 'messageId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(
                name: 'view_token',
                in: 'query',
                required: false,
                description: 'Token firmado devuelto por /view; obligatorio y vigente para adjuntos de mensajes view_once.',
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Archivo privado'),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'No miembro, autor de view_once o token inválido/expirado'),
            new OA\Response(response: 404, description: 'Adjunto no encontrado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function downloadAttachment(Request $request, int $messageId)
    {
        $user = Auth::user();
        $message = Message::with(['attachment', 'conversation'])->findOrFail($messageId);
        if (!$message->conversation->isMember($user->id)) return response()->json(['message' => 'No tienes acceso a este archivo.'], 403);
        if ($message->isDeletedBy($user->id) || !$message->attachment) return response()->json(['message' => 'Archivo no encontrado.'], 404);
        if ($message->view_once) {
            if ((int) $message->user_id === (int) $user->id) {
                return response()->json(['message' => 'El autor no puede descargar un adjunto de una sola vez.'], 403);
            }
            $token = $request->query('view_token');
            if (!is_string($token) || !ViewToken::verify($token, (int) $message->id, (int) $user->id)) {
                return response()->json(['message' => 'Token de vista inválido o expirado.'], 403);
            }
        }
        $disk = Storage::disk('local');
        if (!$disk->exists($message->attachment->storage_key)) return response()->json(['message' => 'Archivo no encontrado.'], 404);
        return $disk->download($message->attachment->storage_key, $message->attachment->original_name, [
            'Content-Type' => $message->attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[OA\Get(
        path: '/api/messages/{messageId}/preview-image',
        summary: 'Obtener imagen de vista previa del enlace',
        description: 'Requiere sesión y membresía actual en la conversación. Sirve sólo la imagen descargada por el servidor para la vista previa del mensaje, con el Content-Type real (JPEG, PNG o WebP), Cache-Control private, no-store y X-Content-Type-Options nosniff. Responde 404 si el mensaje no existe, está oculto para el usuario, no tiene imagen o el archivo almacenado no es una imagen permitida; nunca devuelve HTML ni expone la clave de almacenamiento.',
        tags: ['Mensajes'],
        parameters: [
            new OA\Parameter(
                name: 'messageId',
                in: 'path',
                required: true,
                description: 'ID del mensaje',
                schema: new OA\Schema(type: 'integer', example: 10)
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Imagen privada de la vista previa', content: [
                new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
                new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
            ]),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(response: 403, description: 'El usuario no participa en la conversación'),
            new OA\Response(response: 404, description: 'Mensaje inexistente u oculto, o sin imagen de vista previa'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function previewImage(int $messageId)
    {
        $user = Auth::user();
        $message = Message::with('conversation')->find($messageId);
        if (!$message || !$message->conversation) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }
        if (!$message->conversation->isMember($user->id)) {
            return response()->json(['message' => 'No tienes acceso a esta conversación.'], 403);
        }
        if ($message->isDeletedBy($user->id) || $message->view_once) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $key = $message->link_preview_image;
        $filename = is_string($key) && str_starts_with($key, 'link-previews/')
            ? substr($key, strlen('link-previews/'))
            : '';
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($filename === ''
            || basename($filename) !== $filename
            || !in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($key)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        $actualMime = (new \finfo(FILEINFO_MIME_TYPE))->file($disk->path($key));
        if (!is_string($actualMime) || !in_array($actualMime, $allowedMimes, true)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $stream = $disk->readStream($key);
        if (!is_resource($stream)) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $actualMime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function persistRead(Conversation $conversation, int $userId): array
    {
        $conversation->participants()->updateExistingPivot($userId, ['last_read_at' => now()]);
        $count = $conversation->unreadMessagesCount($userId);
        event(new MessageRead($conversation->id, $userId, $count));
        return ['conversation_id' => $conversation->id, 'user_id' => $userId, 'unread_count' => $count];
    }

    /**
     * Comprueba el token completo `@todos` en minúsculas exactas.
     *
     * No cuenta dentro de otra palabra (`@todos2`, `@todostenis`) ni dentro de
     * un correo (`correo@todos`): el carácter anterior debe ser inicio o no
     * ser letra/dígito/guion bajo/@ y el siguiente no letra/dígito/guion bajo.
     */
    private function hasTodosToken(string $text): bool
    {
        return preg_match('/(?<![\p{L}\p{N}_@])@todos(?![\p{L}\p{N}_])/u', $text) === 1;
    }

    /**
     * Valida que las menciones sean de miembros actuales del grupo.
     *
     * Con `$lock`, bloquea usuarios y filas de membresía para que la validación
     * y la inserción del mensaje sean atómicas frente a salidas o borrados.
     */
    private function validateMentions(Conversation $conversation, int $authorId, array $mentionIds, bool $lock = false): ?\Illuminate\Http\JsonResponse
    {
        if ($mentionIds === []) {
            return null;
        }
        if (!$conversation->is_group) {
            return response()->json(['message' => 'Error de validación', 'errors' => ['mentions' => ['Las menciones sólo están disponibles en conversaciones de grupo.']]], 422);
        }
        if (in_array($authorId, $mentionIds, true)) {
            return response()->json(['message' => 'Error de validación', 'errors' => ['mentions' => ['No puedes mencionarte a ti mismo.']]], 422);
        }

        $usersQuery = User::whereIn('id', $mentionIds);
        $membersQuery = DB::table('conversation_participants')
            ->where('conversation_id', $conversation->id)
            ->whereIn('user_id', $mentionIds);
        if ($lock) {
            $usersQuery->lockForUpdate();
            $membersQuery->lockForUpdate();
        }

        if (count($usersQuery->pluck('id')->all()) !== count($mentionIds)) {
            return response()->json(['message' => 'Error de validación', 'errors' => ['mentions' => ['Alguna mención no corresponde a un usuario válido.']]], 422);
        }
        if (count($membersQuery->pluck('user_id')->all()) !== count($mentionIds)) {
            return response()->json(['message' => 'Error de validación', 'errors' => ['mentions' => ['Sólo puedes mencionar a miembros actuales del grupo.']]], 422);
        }

        return null;
    }

    private function messageData(Message $message, int $viewerId, ?array $reactions = null): ?array
    {
        // Delegado a App\Support\MessagePresenter: una sola forma para todos
        // los listados y para el mensaje fijado.
        return MessagePresenter::data($message, $viewerId, $reactions);
    }

    private function validatedAttachment(\Illuminate\Http\UploadedFile $file): array|\Illuminate\Http\JsonResponse
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $detected = MediaMimeDetector::detect($file->getRealPath());
        $mimeByExtension = [
            'jpg' => ['image/jpeg', 'image/jpeg'], 'jpeg' => ['image/jpeg', 'image/jpeg'],
            'png' => ['image/png', 'image/png'], 'webp' => ['image/webp', 'image/webp'],
            'mp4' => ['video/mp4', 'video/mp4'],
            // WebM puede ser vídeo o nota de voz; se conserva el MIME detectado.
            'webm' => [['audio/webm', 'video/webm'], null],
            'mp3' => ['audio/mpeg', 'audio/mpeg'], 'ogg' => ['audio/ogg', 'audio/ogg'],
            'wav' => [['audio/wav', 'audio/x-wav'], 'audio/wav'], 'pdf' => ['application/pdf', 'application/pdf'],
            'txt' => ['text/plain', 'text/plain'], 'csv' => [['text/csv', 'text/plain'], 'text/csv'],
            'docx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xlsx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'pptx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        ];
        if (!isset($mimeByExtension[$extension])) return $this->attachmentError();
        $allowedDetected = (array) $mimeByExtension[$extension][0];
        if (!in_array($detected, $allowedDetected, true)) return $this->attachmentError();
        $mime = $mimeByExtension[$extension][1] ?? $detected;
        if (in_array($extension, ['docx', 'xlsx', 'pptx'], true)) {
            if (!class_exists(\ZipArchive::class)) return $this->attachmentError();
            $zip = new \ZipArchive();
            if ($zip->open($file->getRealPath()) !== true) return $this->attachmentError();
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
            $hasMacro = collect($names)->contains(fn ($name) => str_contains(strtolower($name), 'vbaproject.bin'));
            $required = match ($extension) { 'docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', default => 'ppt/presentation.xml' };
            $valid = in_array('[Content_Types].xml', $names, true) && in_array($required, $names, true) && !$hasMacro;
            $zip->close();
            if (!$valid) return $this->attachmentError();
        }
        if (in_array($extension, ['txt', 'csv'], true)) {
            $contents = file_get_contents($file->getRealPath());
            if ($contents === false || str_contains($contents, "\0") || !mb_check_encoding($contents, 'UTF-8')) return $this->attachmentError();
        }
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '_', str_replace(['/', '\\'], '_', basename($file->getClientOriginalName())));
        return ['extension' => $extension, 'mime' => $mime, 'size' => $file->getSize(), 'name' => mb_substr(trim($name ?: 'archivo.'.$extension), 0, 255)];
    }

    private function attachmentError(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['message' => 'Formato de adjunto no permitido o contenido inconsistente.', 'errors' => ['attachment' => ['Formato, extensión o contenido no permitido.']]], 422);
    }
}
