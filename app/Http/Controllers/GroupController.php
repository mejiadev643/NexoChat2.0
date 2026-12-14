<?php

namespace App\Http\Controllers;

use App\Events\OwnershipTransferAccepted;
use App\Events\OwnershipTransferCancelled;
use App\Events\OwnershipTransferDeclined;
use App\Events\OwnershipTransferOffered;
use App\Models\Conversation;
use App\Models\OwnershipTransfer;
use App\Models\User;
use App\Support\AvatarUrls;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class GroupController extends Controller
{
    private function group(int $id): Conversation
    {
        return Conversation::where('is_group', true)->findOrFail($id);
    }

    private function authorizeMember(Conversation $conversation, int $userId): ?\Illuminate\Http\JsonResponse
    {
        return $conversation->isMember($userId) ? null : response()->json(['message' => 'No tienes acceso a este grupo.'], 403);
    }

    private function authorizeManager(Conversation $conversation, int $userId, bool $creatorOnly = false): ?\Illuminate\Http\JsonResponse
    {
        if (!$conversation->isMember($userId)) return response()->json(['message' => 'No tienes acceso a este grupo.'], 403);
        $role = $conversation->roleFor($userId);
        $isCreator = $role === 'creator' && (int) $conversation->created_by === $userId;
        if (!$isCreator && ($creatorOnly || $role !== 'admin')) return response()->json(['message' => 'No tienes permisos para esta acción.'], 403);
        return null;
    }

    private function participant(User $user, ?string $role): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => AvatarUrls::forUser($user),
            'is_online' => $user->isOnline(),
            'role' => $role,
        ];
    }

    private function groupData(Conversation $conversation, ?int $viewerId = null): array
    {
        $conversation->load('participants');
        $data = [
            'id' => $conversation->id,
            'name' => $conversation->name,
            'is_group' => true,
            'avatar_url' => AvatarUrls::forConversation($conversation),
            'created_by' => $conversation->created_by,
            'archived_at' => $conversation->archived_at,
            'participants' => $conversation->participants->map(fn (User $u) => $this->participant($u, $u->pivot->role))->values(),
            'created_at' => $conversation->created_at,
            'updated_at' => $conversation->updated_at,
        ];

        // La oferta se expone sólo a sus dos partes para reconciliar la UI tras reconectar.
        $offer = $conversation->ownershipTransfers()->where('status', 'pending')->latest('id')->first();
        if ($offer && $viewerId !== null && in_array($viewerId, [(int) $offer->from_user_id, (int) $offer->to_user_id], true)) {
            $data['pending_transfer'] = [
                'id' => $offer->id,
                'requested_by_id' => $offer->from_user_id,
                'target_id' => $offer->to_user_id,
                'created_at' => $offer->created_at,
            ];
        }

        return $data;
    }

    #[OA\Get(path: '/api/conversations/{conversationId}', summary: 'Consultar perfil de grupo', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Perfil del grupo; pending_transfer sólo aparece para creador y destinatario de la oferta pendiente.', content: new OA\JsonContent(ref: '#/components/schemas/GroupProfile')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'No miembro'), new OA\Response(response: 404, description: 'Grupo no encontrado')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function show(Request $request, int $conversationId)
    {
        $group = $this->group($conversationId);
        if ($denied = $this->authorizeMember($group, $request->user()->id)) return $denied;
        return response()->json($this->groupData($group, $request->user()->id));
    }

    #[OA\Patch(path: '/api/conversations/{conversationId}', summary: 'Actualizar grupo', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'name', type: 'string', maxLength: 255)])), responses: [new OA\Response(response: 200, description: 'Perfil actualizado; pending_transfer sólo aparece para creador y destinatario.', content: new OA\JsonContent(ref: '#/components/schemas/GroupProfile')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sin permisos'), new OA\Response(response: 422, description: 'Validación')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function update(Request $request, int $conversationId)
    {
        $group = $this->group($conversationId);
        if ($denied = $this->authorizeManager($group, $request->user()->id)) return $denied;
        if ($group->archived_at) return response()->json(['message' => 'El grupo está archivado.'], 403);
        $data = Validator::make($request->all(), ['name' => 'sometimes|required|string|max:255'])->validate();
        $result = DB::transaction(function () use ($request, $conversationId, $data) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            if ($denied = $this->authorizeManager($group, (int) $request->user()->id)) return ['response' => $denied];
            if ($group->archived_at) return ['response' => response()->json(['message' => 'El grupo está archivado.'], 403)];

            $group->update($data);

            return ['group' => $group->fresh()];
        });

        if (isset($result['response'])) return $result['response'];

        return response()->json($this->groupData($result['group'], $request->user()->id));
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/participants', summary: 'Agregar miembros al grupo', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['user_ids'], properties: [new OA\Property(property: 'user_ids', type: 'array', items: new OA\Items(type: 'integer'))])), responses: [new OA\Response(response: 200, description: 'Perfil actualizado; pending_transfer sólo aparece para creador y destinatario.', content: new OA\JsonContent(ref: '#/components/schemas/GroupProfile')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sin permisos'), new OA\Response(response: 422, description: 'Validación o límite')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function addParticipants(Request $request, int $conversationId)
    {
        $group = $this->group($conversationId);
        if ($denied = $this->authorizeManager($group, $request->user()->id)) return $denied;
        if ($group->archived_at) return response()->json(['message' => 'El grupo está archivado.'], 403);
        $data = Validator::make($request->all(), ['user_ids' => 'required|array|min:1', 'user_ids.*' => 'required|integer|exists:users,id'])->validate();
        return DB::transaction(function () use ($group, $data, $request) {
            $locked = Conversation::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $role = $locked->roleFor($request->user()->id);
            if (!in_array($role, ['creator', 'admin'], true)) return response()->json(['message' => 'No tienes permisos para esta acción.'], 403);
            if ($locked->archived_at) return response()->json(['message' => 'El grupo está archivado.'], 403);
            $newIds = array_values(array_diff(array_unique($data['user_ids']), $locked->participants()->pluck('users.id')->all()));
            if ($locked->participants()->count() + count($newIds) > 100) {
                return response()->json(['message' => 'El grupo admite como máximo 100 participantes.', 'errors' => ['user_ids' => ['Se supera el límite de participantes.']]], 422);
            }
            foreach ($newIds as $id) $locked->participants()->attach($id, ['role' => 'member']);
            return response()->json($this->groupData($locked->fresh(), $request->user()->id));
        });
    }

    #[OA\Delete(path: '/api/conversations/{conversationId}/participants/{userId}', summary: 'Retirar miembro', description: 'El creador puede retirar miembros/admins excepto al creador; un admin sólo puede retirar miembros regulares. Si el usuario retirado es destinatario de una oferta pendiente de transferencia, la transición de la oferta a cancelled y la retirada ocurren en la misma transacción. Después del commit se emite ownership.transfer.cancelled a user.{requested_by_id} y user.{target_id}, con payload exacto {conversation_id, requested_by_id, target_id}; propietario y roles no cambian.', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')), new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Miembro retirado; si era destinatario de oferta pending, ésta se cancela en la misma transacción y el evento ownership.transfer.cancelled con payload {conversation_id, requested_by_id, target_id} se emite post-commit.'), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sin permisos'), new OA\Response(response: 404, description: 'Miembro no encontrado')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function removeParticipant(Request $request, int $conversationId, int $userId)
    {
        $group = $this->group($conversationId);
        if ($denied = $this->authorizeManager($group, $request->user()->id)) return $denied;
        if ($group->archived_at) return response()->json(['message' => 'El grupo está archivado.'], 403);
        $result = DB::transaction(function () use ($request, $conversationId, $userId) {
            $locked = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $actorId = (int) $request->user()->id;
            if ($denied = $this->authorizeManager($locked, $actorId)) return ['response' => $denied];
            if ($locked->archived_at) return ['response' => response()->json(['message' => 'El grupo está archivado.'], 403)];

            $target = $locked->participants()->where('users.id', $userId)->firstOrFail();
            if ($target->pivot->role === 'creator') {
                return ['response' => response()->json(['message' => 'No se puede retirar al creador.'], 403)];
            }
            if ($locked->roleFor($actorId) !== 'creator' && $target->pivot->role !== 'member') {
                return ['response' => response()->json(['message' => 'Un administrador sólo puede retirar miembros regulares.'], 403)];
            }

            $offer = $locked->ownershipTransfers()->where('status', 'pending')->lockForUpdate()->latest('id')->first();
            $cancelledOffer = $offer && (int) $offer->to_user_id === $userId ? $offer : null;
            if ($cancelledOffer) $cancelledOffer->update(['status' => 'cancelled']);
            $locked->participants()->detach($userId);

            return ['cancelled_offer' => $cancelledOffer];
        });
        if (isset($result['response'])) return $result['response'];

        if ($result['cancelled_offer']) {
            event(new OwnershipTransferCancelled(
                (int) $conversationId,
                (int) $result['cancelled_offer']->from_user_id,
                (int) $result['cancelled_offer']->to_user_id,
            ));
        }

        return response()->json(['message' => 'Miembro retirado.']);
    }

    #[OA\Patch(path: '/api/conversations/{conversationId}/participants/{userId}/role', summary: 'Cambiar rol de miembro', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')), new OA\Parameter(name: 'userId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['role'], properties: [new OA\Property(property: 'role', type: 'string', enum: ['admin', 'member'])])), responses: [new OA\Response(response: 200, description: 'Perfil actualizado; pending_transfer sólo aparece para creador y destinatario.', content: new OA\JsonContent(ref: '#/components/schemas/GroupProfile')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sólo creador o rol del creador no modificable'), new OA\Response(response: 422, description: 'El rol debe ser admin o member')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function updateRole(Request $request, int $conversationId, int $userId)
    {
        $data = Validator::make($request->all(), ['role' => 'required|in:admin,member'])->validate();
        $result = DB::transaction(function () use ($request, $conversationId, $userId, $data) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $actorId = (int) $request->user()->id;

            if ($denied = $this->authorizeManager($group, $actorId, true)) return ['response' => $denied];
            if ($group->archived_at) return ['response' => response()->json(['message' => 'El grupo está archivado.'], 403)];

            $target = $group->participants()->where('users.id', $userId)->firstOrFail();
            if ($target->pivot->role === 'creator') {
                return ['response' => response()->json(['message' => 'El rol del creador no se puede cambiar.'], 403)];
            }

            $group->participants()->updateExistingPivot($userId, ['role' => $data['role']]);

            return ['group' => $group->fresh()];
        });

        if (isset($result['response'])) return $result['response'];

        return response()->json($this->groupData($result['group'], $request->user()->id));
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/leave', summary: 'Salir del grupo', description: 'Si quien sale es destinatario de una oferta pendiente de transferencia, la transición de la oferta a cancelled y la salida ocurren en la misma transacción. Después del commit se emite ownership.transfer.cancelled a user.{requested_by_id} y user.{target_id}, con payload exacto {conversation_id, requested_by_id, target_id}; propietario y roles no cambian.', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Se salió del grupo; si el actor era destinatario de oferta pending, ésta se cancela en la misma transacción y el evento ownership.transfer.cancelled con payload {conversation_id, requested_by_id, target_id} se emite post-commit.'), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Creador debe transferir o archivar')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function leave(Request $request, int $conversationId)
    {
        $group = $this->group($conversationId);
        if ($denied = $this->authorizeMember($group, $request->user()->id)) return $denied;
        if ($group->archived_at) return response()->json(['message' => 'El grupo archivado conserva sus miembros actuales.'], 403);
        if ((int) $group->created_by === (int) $request->user()->id) return response()->json(['message' => 'El creador debe transferir la propiedad o archivar el grupo antes de salir.'], 403);
        $result = DB::transaction(function () use ($request, $conversationId) {
            $locked = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $userId = (int) $request->user()->id;
            if ($denied = $this->authorizeMember($locked, $userId)) return ['response' => $denied];
            if ($locked->archived_at) {
                return ['response' => response()->json(['message' => 'El grupo archivado conserva sus miembros actuales.'], 403)];
            }
            if ((int) $locked->created_by === $userId) {
                return ['response' => response()->json(['message' => 'El creador debe transferir la propiedad o archivar el grupo antes de salir.'], 403)];
            }

            $offer = $locked->ownershipTransfers()->where('status', 'pending')->lockForUpdate()->latest('id')->first();
            $cancelledOffer = $offer && (int) $offer->to_user_id === $userId ? $offer : null;
            if ($cancelledOffer) $cancelledOffer->update(['status' => 'cancelled']);
            $locked->participants()->detach($userId);

            return ['cancelled_offer' => $cancelledOffer];
        });
        if (isset($result['response'])) return $result['response'];

        if ($result['cancelled_offer']) {
            event(new OwnershipTransferCancelled(
                (int) $conversationId,
                (int) $result['cancelled_offer']->from_user_id,
                (int) $result['cancelled_offer']->to_user_id,
            ));
        }

        return response()->json(['message' => 'Has salido del grupo.']);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/transfer-ownership', summary: 'Proponer transferencia de propiedad', description: 'Sólo el creador puede proponer un usuario que ya participa. Responde 202 y mantiene owner/roles sin cambios hasta la aceptación del destinatario.', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['user_id'], properties: [new OA\Property(property: 'user_id', type: 'integer')])), responses: [new OA\Response(response: 202, description: 'Oferta creada y pendiente de aceptación', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sólo creador'), new OA\Response(response: 422, description: 'Destinatario inválido')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function proposeTransfer(Request $request, int $conversationId)
    {
        $data = Validator::make($request->all(), ['user_id' => 'required|integer|exists:users,id'])->validate();
        $result = DB::transaction(function () use ($request, $conversationId, $data) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            if ((int) $group->created_by !== (int) $request->user()->id || $group->roleFor($request->user()->id) !== 'creator') {
                return ['response' => response()->json(['message' => 'Sólo el creador puede proponer una transferencia.'], 403)];
            }
            if ($group->archived_at) return ['response' => response()->json(['message' => 'El grupo está archivado.'], 403)];
            if (!$group->isMember((int) $data['user_id']) || (int) $data['user_id'] === (int) $request->user()->id) {
                return ['response' => response()->json(['message' => 'El destinatario debe ser otro miembro actual.', 'errors' => ['user_id' => ['Destinatario no válido.']]], 422)];
            }
            if ($group->ownershipTransfers()->where('status', 'pending')->exists()) {
                return ['response' => response()->json(['message' => 'Ya existe una oferta pendiente.'], 422)];
            }
            $group->ownershipTransfers()->create(['from_user_id' => $request->user()->id, 'to_user_id' => $data['user_id'], 'status' => 'pending']);
            return ['group' => $group, 'target_id' => (int) $data['user_id']];
        });
        if (isset($result['response'])) return $result['response'];

        // El evento se emite después del commit: el canal privado sólo lo recibe el destinatario.
        $requester = $request->user();
        event(new OwnershipTransferOffered(
            (int) $result['group']->id,
            $result['group']->name,
            $result['target_id'],
            ['id' => $requester->id, 'name' => $requester->name, 'avatar_url' => AvatarUrls::forUser($requester)],
        ));

        return response()->json(['message' => 'Oferta de transferencia pendiente de aceptación.'], 202);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/transfer-ownership/accept', summary: 'Aceptar transferencia de propiedad', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Propiedad transferida'), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'No destinatario'), new OA\Response(response: 422, description: 'Oferta inválida')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function acceptTransfer(Request $request, int $conversationId)
    {
        $result = DB::transaction(function () use ($request, $conversationId) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            if ($group->archived_at) return ['response' => response()->json(['message' => 'El grupo está archivado.'], 403)];
            $offer = OwnershipTransfer::where('conversation_id', $group->id)->where('status', 'pending')->lockForUpdate()->latest('id')->first();
            if (!$offer) return ['response' => response()->json(['message' => 'No existe una oferta vigente.'], 422)];
            if ((int) $offer->to_user_id !== (int) $request->user()->id) return ['response' => response()->json(['message' => 'Sólo el destinatario puede aceptar la oferta.'], 403)];
            if ((int) $offer->from_user_id !== (int) $group->created_by || !$group->isMember((int) $offer->to_user_id)) {
                return ['response' => response()->json(['message' => 'La oferta ya no es válida.'], 422)];
            }
            $previous = (int) $group->created_by;
            $newOwner = (int) $offer->to_user_id;
            $group->update(['created_by' => $newOwner]);
            $group->participants()->updateExistingPivot($previous, ['role' => 'admin']);
            $group->participants()->updateExistingPivot($newOwner, ['role' => 'creator']);
            $offer->update(['status' => 'accepted', 'accepted_at' => now()]);
            return ['previous_creator_id' => $previous, 'created_by' => $newOwner];
        });
        if (isset($result['response'])) return $result['response'];

        // El grupo ya persistió el cambio: el evento sale después del commit.
        event(new OwnershipTransferAccepted((int) $conversationId, $result['previous_creator_id'], $result['created_by']));
        $group = Conversation::findOrFail($conversationId);

        return response()->json(['message' => 'Propiedad transferida.', 'group' => $this->groupData($group, $request->user()->id)]);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/transfer-ownership/cancel', summary: 'Cancelar transferencia pendiente', description: 'Sólo el creador puede cancelar su oferta pendiente. La transición a cancelled se guarda antes de emitir, y ownership.transfer.cancelled se emite después del commit en user.{requested_by_id} y user.{target_id}, con payload exacto {conversation_id, requested_by_id, target_id}. No cambia propietario ni roles; la misma transición y evento aplican si el destinatario sale o es retirado.', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Oferta cancelada; evento post-commit ownership.transfer.cancelled a ambas partes con payload exacto {conversation_id, requested_by_id, target_id}.'), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sólo creador'), new OA\Response(response: 422, description: 'Sin oferta pendiente')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function cancelTransfer(Request $request, int $conversationId)
    {
        $result = DB::transaction(function () use ($request, $conversationId) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            if ((int) $group->created_by !== (int) $request->user()->id || $group->roleFor($request->user()->id) !== 'creator') {
                return ['response' => response()->json(['message' => 'Sólo el creador puede cancelar la oferta.'], 403)];
            }
            $offer = OwnershipTransfer::where('conversation_id', $group->id)->where('status', 'pending')->lockForUpdate()->latest('id')->first();
            if (!$offer) return ['response' => response()->json(['message' => 'No existe una oferta pendiente.'], 422)];
            if ((int) $offer->from_user_id !== (int) $request->user()->id) {
                return ['response' => response()->json(['message' => 'Sólo el creador puede cancelar la oferta.'], 403)];
            }
            $offer->update(['status' => 'cancelled']);
            return ['offer' => $offer];
        });
        if (isset($result['response'])) return $result['response'];

        event(new OwnershipTransferCancelled((int) $conversationId, (int) $result['offer']->from_user_id, (int) $result['offer']->to_user_id));
        return response()->json(['message' => 'Oferta de transferencia cancelada.']);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/transfer-ownership/decline', summary: 'Declinar transferencia pendiente', description: 'Sólo el destinatario actual puede declinar la oferta. La oferta termina sin cambiar propietario ni roles y se notifica a ambas partes.', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Oferta declinada', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'No destinatario'), new OA\Response(response: 422, description: 'Sin oferta pendiente')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function declineTransfer(Request $request, int $conversationId)
    {
        $result = DB::transaction(function () use ($request, $conversationId) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            $offer = OwnershipTransfer::where('conversation_id', $group->id)->where('status', 'pending')->lockForUpdate()->latest('id')->first();
            if (!$offer) return ['response' => response()->json(['message' => 'No existe una oferta pendiente.'], 422)];
            if ((int) $offer->to_user_id !== (int) $request->user()->id) {
                return ['response' => response()->json(['message' => 'Sólo el destinatario puede declinar la oferta.'], 403)];
            }
            $offer->update(['status' => 'declined']);
            return ['offer' => $offer];
        });
        if (isset($result['response'])) return $result['response'];

        event(new OwnershipTransferDeclined((int) $conversationId, (int) $result['offer']->from_user_id, (int) $result['offer']->to_user_id));
        return response()->json(['message' => 'Oferta de transferencia declinada.']);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/archive', summary: 'Archivar grupo', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], responses: [new OA\Response(response: 200, description: 'Grupo archivado; pending_transfer sólo aparece para creador y destinatario.', content: new OA\JsonContent(properties: [new OA\Property(property: 'message', type: 'string'), new OA\Property(property: 'group', ref: '#/components/schemas/GroupProfile')])), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sólo creador')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function archive(Request $request, int $conversationId)
    {
        $result = DB::transaction(function () use ($request, $conversationId) {
            $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
            if ($denied = $this->authorizeManager($group, (int) $request->user()->id, true)) return ['response' => $denied];
            if (!$group->archived_at) $group->update(['archived_at' => now()]);

            return ['group' => $group->fresh()];
        });

        if (isset($result['response'])) return $result['response'];

        return response()->json([
            'message' => 'Grupo archivado en modo lectura.',
            'group' => $this->groupData($result['group'], $request->user()->id),
        ]);
    }

    #[OA\Post(path: '/api/conversations/{conversationId}/avatar', summary: 'Actualizar foto del grupo', description: 'Sólo creador/admin en grupos activos. JPEG/PNG/WebP hasta 5,242,880 bytes en almacenamiento local privado.', tags: ['Grupos'], parameters: [new OA\Parameter(name: 'conversationId', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['avatar'], properties: [new OA\Property(property: 'avatar', type: 'string', format: 'binary')]))), responses: [new OA\Response(response: 200, description: 'Foto guardada; no se devuelve clave ni ruta de almacenamiento.', content: new OA\JsonContent(ref: '#/components/schemas/GroupAvatarUploadResponse')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 403, description: 'Sin permisos'), new OA\Response(response: 422, description: 'Foto inválida')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function uploadAvatar(Request $request, int $conversationId)
    {
        $group = $this->group($conversationId);
        if ($denied = $this->authorizeManager($group, $request->user()->id)) return $denied;
        if ($group->archived_at) return response()->json(['message' => 'El grupo está archivado.'], 403);
        $data = Validator::make($request->all(), ['avatar' => 'required|file|max:5120|mimes:jpg,jpeg,png,webp'])->validate();
        $file = $data['avatar'];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $extension = strtolower($file->getClientOriginalExtension());
        if (!isset($allowed[$extension]) || $allowed[$extension] !== $mime) return response()->json(['message' => 'El contenido de la foto no coincide con su extensión.', 'errors' => ['avatar' => ['Formato no permitido.']]], 422);
        $key = 'group-avatars/'.Str::uuid().'.'.$extension;
        $writeAttempted = false;

        try {
            $result = DB::transaction(function () use ($request, $conversationId, $file, $key, &$writeAttempted) {
                $group = Conversation::where('is_group', true)->whereKey($conversationId)->lockForUpdate()->firstOrFail();
                if ($denied = $this->authorizeManager($group, (int) $request->user()->id)) return ['response' => $denied];
                if ($group->archived_at) return ['response' => response()->json(['message' => 'El grupo está archivado.'], 403)];

                // Mantener el lock hasta guardar la foto y actualizar el grupo evita competir con archivo/transferencia.
                $writeAttempted = true;
                if (!Storage::disk('local')->putFileAs('group-avatars', $file, basename($key))) {
                    return ['response' => response()->json(['message' => 'No se pudo guardar la foto.'], 500)];
                }

                $group->update(['avatar' => $key]);

                return ['group' => $group->fresh()];
            });
        } catch (\Throwable $exception) {
            if (!$writeAttempted) throw $exception;
            Storage::disk('local')->delete($key);
            return response()->json(['message' => 'No se pudo actualizar la foto.'], 500);
        }

        if (isset($result['response'])) {
            if ($writeAttempted) Storage::disk('local')->delete($key);
            return $result['response'];
        }

        return response()->json(['message' => 'Foto del grupo actualizada.', 'avatar_url' => AvatarUrls::forConversation($result['group'])]);
    }
}
