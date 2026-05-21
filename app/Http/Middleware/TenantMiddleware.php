<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (!$token) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $organization = Organization::withoutGlobalScopes()
            ->where('api_token', $token)
            ->first();

        if (!$organization) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        // Bind as request-scoped singleton
        app()->instance(Organization::class, $organization);

        return $next($request);
    }
}
