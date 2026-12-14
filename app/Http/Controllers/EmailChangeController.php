<?php

namespace App\Http\Controllers;

use App\Mail\EmailChangeMail;
use App\Models\EmailChangeChallenge;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class EmailChangeController extends Controller
{
    #[OA\Post(path: '/api/profile/email-change', summary: 'Iniciar cambio de email', description: 'Requiere sesión/CSRF, rate limit de 3 solicitudes por hora y responde de forma genérica aunque la dirección ya exista. El email vigente no cambia hasta confirmar el token de un solo uso, válido 60 minutos.' , tags: ['Perfil'], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email'], properties: [new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255)])), responses: [new OA\Response(response: 202, description: 'Solicitud aceptada sin revelar existencia'), new OA\Response(response: 401, description: 'No autenticado'), new OA\Response(response: 422, description: 'Email inválido')], security: [['sessionCookie' => []], ['bearerAuth' => []]])]
    public function start(Request $request)
    {
        $data = Validator::make($request->all(), ['email' => 'required|string|email|max:255'])->validate();
        $user = $request->user();
        $email = mb_strtolower($data['email']);

        // Respuesta idéntica cuando la dirección ya está ocupada: no confirmar existencia.
        if (User::where('email', $email)->whereKeyNot($user->id)->exists()) {
            return response()->json(['message' => 'Si el cambio puede realizarse, recibirás instrucciones en la dirección indicada.'], 202);
        }

        $secret = Str::random(48);
        $expiresAt = now()->addMinutes(60);
        $payload = rtrim(strtr(base64_encode(json_encode([
            'user' => $user->id,
            'email' => $email,
            'expires' => $expiresAt->timestamp,
            'nonce' => $secret,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $token = $payload.'.'.hash_hmac('sha256', $payload, (string) config('app.key'));
        $hash = hash('sha256', $token);

        DB::transaction(function () use ($user, $email, $expiresAt, $hash) {
            $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $account->forceFill(['pending_email' => $email])->save();
            EmailChangeChallenge::updateOrCreate(['user_id' => $account->id], [
                'email' => $email,
                'token_hash' => $hash,
                'expires_at' => $expiresAt,
                'consumed_at' => null,
            ]);
        });

        $frontend = $this->frontendBaseUrl($request);
        $link = $frontend.'/confirmar-cambio-email?token='.rawurlencode($token);
        \Illuminate\Support\Facades\Mail::to($email)->send(new EmailChangeMail($link));

        return response()->json(['message' => 'Si el cambio puede realizarse, recibirás instrucciones en la dirección indicada.'], 202);
    }

    #[OA\Post(path: '/api/profile/email-change/confirm', summary: 'Confirmar cambio de email', description: 'No requiere sesión: valida y consume atómicamente el token firmado de un solo uso, válido 60 minutos. Rate limit de 10 intentos por minuto; replay, alteración y expiración no cambian la cuenta.' , tags: ['Perfil'], requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['token'], properties: [new OA\Property(property: 'token', type: 'string') ])), responses: [new OA\Response(response: 200, description: 'Email actualizado'), new OA\Response(response: 422, description: 'Token inválido, expirado o usado')], security: [])]
    public function confirm(Request $request)
    {
        $data = Validator::make($request->all(), ['token' => 'required|string|max:2048'])->validate();
        $token = $data['token'];
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], (string) config('app.key')), $parts[1])) {
            return response()->json(['message' => 'El enlace no es válido o ya fue utilizado.'], 422);
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $claims = $json === false ? null : json_decode($json, true);
        if (!is_array($claims) || !isset($claims['user'], $claims['email'], $claims['expires']) || (int) $claims['expires'] <= now()->timestamp) {
            return response()->json(['message' => 'El enlace no es válido o ya fue utilizado.'], 422);
        }
        $hash = hash('sha256', $token);

        $updated = DB::transaction(function () use ($claims, $hash) {
            $challenge = EmailChangeChallenge::where('user_id', $claims['user'])->lockForUpdate()->first();
            $user = User::whereKey($claims['user'])->lockForUpdate()->first();
            if (!$challenge || !$user || $challenge->consumed_at || $challenge->expires_at->isPast() ||
                !hash_equals($challenge->token_hash, $hash) || !hash_equals($challenge->email, (string) $claims['email']) ||
                !hash_equals((string) $user->pending_email, (string) $claims['email']) ||
                User::where('email', $claims['email'])->whereKeyNot($user->id)->exists()) return false;
            $user->forceFill(['email' => $challenge->email, 'pending_email' => null, 'email_verified_at' => now()])->save();
            $challenge->update(['consumed_at' => now()]);
            return true;
        });

        if (!$updated) return response()->json(['message' => 'El enlace no es válido o ya fue utilizado.'], 422);
        return response()->json(['message' => 'Email actualizado correctamente.']);
    }

    /**
     * Base del frontend para el enlace de confirmación.
     *
     * Prioriza `FRONTEND_URL` si está configurada. Si no, usa el origen de la
     * petición cuando es loopback o una IP privada (LAN sin dominio); así el
     * enlace no apunta al `localhost` del servidor para clientes de la red.
     */
    private function frontendBaseUrl(Request $request): string
    {
        $explicit = config('app.frontend_url');
        if (is_string($explicit) && trim($explicit) !== '') {
            return rtrim(trim($explicit), '/');
        }

        foreach (['origin', 'referer'] as $header) {
            $value = trim((string) $request->headers->get($header, ''));
            if ($value === '') continue;
            $parts = parse_url($value);
            $host = $parts['host'] ?? null;
            if (!$host || !$this->isLocalOrPrivateHost($host)) continue;
            $scheme = $parts['scheme'] ?? 'http';
            $port = isset($parts['port']) ? ':'.$parts['port'] : '';
            return $scheme.'://'.$host.$port;
        }

        return 'http://localhost:3000';
    }

    private function isLocalOrPrivateHost(string $host): bool
    {
        $host = strtolower($host);
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) return true;
        if (!preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/', $host, $m)) return false;
        [$first, $second] = [(int) $m[1], (int) $m[2]];
        return $first === 10
            || ($first === 172 && $second >= 16 && $second <= 31)
            || ($first === 192 && $second === 168);
    }
}
