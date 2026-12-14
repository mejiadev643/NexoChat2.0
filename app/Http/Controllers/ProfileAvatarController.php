<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Support\AvatarUrls;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class ProfileAvatarController extends Controller
{
    #[OA\Post(path: '/api/profile/avatar', summary: 'Actualizar foto personal', description: 'Sólo modifica la foto del usuario autenticado. JPEG/PNG/WebP con máximo 5,242,880 bytes en almacenamiento local privado.', tags: ['Perfil'], requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(type: 'object', required: ['avatar'], properties: [new OA\Property(property: 'avatar', type: 'string', format: 'binary')]))), responses: [new OA\Response(response: 200, description: 'Foto guardada; no se devuelve clave ni ruta de almacenamiento.', content: new OA\JsonContent(ref: '#/components/schemas/ProfileAvatarUploadResponse')), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 422, description: 'Foto inválida')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function upload(Request $request)
    {
        $data = Validator::make($request->all(), ['avatar' => 'required|file|max:5120|mimes:jpg,jpeg,png,webp'])->validate();
        $file = $data['avatar'];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $extensions = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $extension = strtolower($file->getClientOriginalExtension());
        if (!isset($extensions[$extension]) || $extensions[$extension] !== $mime) {
            return response()->json(['message' => 'El contenido de la foto no coincide con su extensión.', 'errors' => ['avatar' => ['Formato no permitido.']]], 422);
        }
        $user = $request->user();
        $key = 'profile-avatars/'.Str::uuid().'.'.$extension;
        if (!Storage::disk('local')->putFileAs('profile-avatars', $file, basename($key))) return response()->json(['message' => 'No se pudo guardar la foto.'], 500);
        try {
            $user->update(['avatar' => $key]);
        } catch (\Throwable) {
            Storage::disk('local')->delete($key);
            return response()->json(['message' => 'No se pudo actualizar la foto.'], 500);
        }
        return response()->json(['message' => 'Foto personal actualizada.', 'avatar_url' => AvatarUrls::forUser($user->fresh())]);
    }
}
