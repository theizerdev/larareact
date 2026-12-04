<?php

namespace App\Http\Middleware;

use App\Models\CrmInbox\CrmApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCrmApiKey
{
    public function handle(Request $request, Closure $next, ?string $requiredScope = null): Response
    {
        $token = $this->extractToken($request);

        if ($token === null || $token === '') {
            return response()->json(['message' => 'API Key requerida.'], 401);
        }

        $apiKey = CrmApiKey::where('key_hash', hash('sha256', $token))->first();

        if (! $apiKey || ! $apiKey->is_active) {
            return response()->json(['message' => 'API Key inválida o revocada.'], 401);
        }

        if ($requiredScope !== null && $requiredScope !== '' && ! $apiKey->hasScope($requiredScope)) {
            return response()->json([
                'message' => 'Scope insuficiente.',
                'required_scope' => $requiredScope,
            ], 403);
        }

        $apiKey->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('crm_api_key', $apiKey);

        return $next($request);
    }

    private function extractToken(Request $request): ?string
    {
        $header = trim((string) $request->header('X-API-Key', ''));
        if ($header !== '') {
            return $header;
        }

        $bearer = $request->bearerToken();
        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }

        return null;
    }
}
