<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\AvatarUrls;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use OpenApi\Attributes as OA;

class AuthController extends Controller
{
    /**
     * Registra un usuario y abre una sesión de Sanctum SPA.
     */
    #[OA\Post(
        path: '/api/register',
        summary: 'Registrar usuario',
        description: 'Crea el usuario, inicia sesión y establece la cookie httpOnly. No devuelve access_token.',
        tags: ['Autenticación'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name', 'email', 'password', 'password_confirmation'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Ana Pérez'),
                    new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 255, example: 'ana@example.test'),
                    new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 8, example: 'password123'),
                    new OA\Property(property: 'password_confirmation', type: 'string', format: 'password', example: 'password123'),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 20, nullable: true, example: '+57 300 000 0000'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Usuario creado y sesión iniciada',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'user', ref: '#/components/schemas/User')]
                )
            ),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: []
    )]
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'confirmed', Password::min(8)],
            'phone' => 'sometimes|string|max:20',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'phone' => $request->phone,
        ]);

        // La sesión se crea en el guard web; el navegador recibe la cookie httpOnly.
        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['user' => $this->authUserData($user)], 201);
    }

    /**
     * Inicia sesión con email y contraseña.
     * No devuelve token: la autenticación viaja en la cookie de sesión.
     */
    #[OA\Post(
        path: '/api/login',
        summary: 'Iniciar sesión',
        description: 'Valida las credenciales y establece la cookie de sesión httpOnly. Requiere haber llamado antes a /sanctum/csrf-cookie.',
        tags: ['Autenticación'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['email', 'password'],
                properties: [
                    new OA\Property(property: 'email', type: 'string', format: 'email', example: 'ana@example.test'),
                    new OA\Property(property: 'password', type: 'string', format: 'password', example: 'password123'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Sesión iniciada',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'user', ref: '#/components/schemas/User')]
                )
            ),
            new OA\Response(
                response: 401,
                description: 'Credenciales inválidas',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'message', type: 'string', example: 'Credenciales inválidas')]
                )
            ),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: []
    )]
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        if (!Auth::attempt($request->only('email', 'password'))) {
            return response()->json([
                'message' => 'Credenciales inválidas',
            ], 401);
        }

        // Evita fijación de sesión después de autenticar.
        $request->session()->regenerate();

        return response()->json([
            'user' => $this->authUserData($request->user()),
        ]);
    }

    /**
     * Cierra la sesión actual e invalida la cookie.
     */
    #[OA\Post(
        path: '/api/logout',
        summary: 'Cerrar sesión',
        description: 'Invalida la sesión actual y la cookie httpOnly. No devuelve contenido.',
        tags: ['Autenticación'],
        responses: [
            new OA\Response(response: 204, description: 'Sesión cerrada'),
            new OA\Response(response: 401, description: 'No autenticado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function logout(Request $request)
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    /**
     * Cierra la sesión y revoca los tokens Bearer del usuario.
     * Útil para clientes no navegador o sesiones antiguas.
     */
    #[OA\Post(
        path: '/api/logout-all',
        summary: 'Cerrar todas las sesiones',
        description: 'Invalida la sesión actual y revoca todos los tokens Bearer del usuario.',
        tags: ['Autenticación'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Sesiones cerradas',
                content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function logoutAll(Request $request)
    {
        $request->user()->tokens()->delete();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Todas las sesiones cerradas exitosamente',
        ]);
    }

    /**
     * Devuelve el usuario autenticado y sus conversaciones.
     */
    #[OA\Get(
        path: '/api/profile',
        summary: 'Obtener perfil',
        description: 'Devuelve sólo los campos del perfil propio: id, name, email, phone y avatar_url autenticado o null.',
        tags: ['Autenticación'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Perfil del usuario',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'user', ref: '#/components/schemas/Profile')]
                )
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function userProfile(Request $request)
    {
        return response()->json([
            'user' => $this->profileData($request->user()),
        ]);
    }

    /**
     * Actualiza los datos permitidos del perfil.
     */
    #[OA\Put(
        path: '/api/profile',
        summary: 'Actualizar perfil',
        description: 'Actualiza nombre y teléfono del usuario autenticado. El email se cambia mediante el flujo de verificación; la foto se carga como multipart privado.',
        tags: ['Autenticación'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Ana Pérez'),
                    new OA\Property(property: 'phone', type: 'string', maxLength: 20, nullable: true, example: '+57 300 000 0000'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Perfil actualizado',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'user', ref: '#/components/schemas/Profile')]
                )
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
            new OA\Response(
                response: 422,
                description: 'Datos inválidos',
                content: new OA\JsonContent(ref: '#/components/schemas/ValidationError')
            ),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'email' => 'prohibited',
            'phone' => 'sometimes|nullable|string|max:20',
            'avatar' => 'prohibited',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Error de validación', 'errors' => $validator->errors()], 422);
        }

        $user->update($validator->validated());

        return response()->json([
            'user' => $this->profileData($user->fresh()),
        ]);
    }

    /**
     * Prueba de vida para saber si la sesión sigue activa.
     */
    #[OA\Get(
        path: '/api/ping',
        summary: 'Verificar sesión',
        description: 'Devuelve pong si la sesión o el token siguen activos.',
        tags: ['Autenticación'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Sesión activa',
                content: new OA\JsonContent(
                    properties: [new OA\Property(property: 'message', type: 'string', example: 'pong')]
                )
            ),
            new OA\Response(response: 401, description: 'No autenticado'),
        ],
        security: [['sessionCookie' => []], ['bearerAuth' => []]]
    )]
    public function ping()
    {
        return response()->json(['message' => 'pong'], 200);
    }

    private function profileData(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_url' => AvatarUrls::forUser($user),
        ];
    }

    private function authUserData(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at,
            'avatar_url' => AvatarUrls::forUser($user),
            'phone' => $user->phone,
            'status' => $user->status,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ];
    }
}
