<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function login(LoginRequest $request): JsonResponse
    {
        [$user, $token, $expiresAt] = $this->auth->login($request->input('email'), $request->input('password'));

        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_at' => $expiresAt->format('Y-m-d\TH:i:s.u\Z'),
            'user' => new UserResource($user),
        ]);
    }

    /** Revokes only the token used for this request; other devices stay signed in. */
    public function logout(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();
        Log::info('logout', ['user_id' => $request->user()->id, 'token_id' => $token->id]);
        $token->delete();

        return response()->noContent();
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
