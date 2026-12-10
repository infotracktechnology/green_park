<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Models\UserSession;

class CheckApiSession
{
    public function handle(Request $request, Closure $next)
    {
        // Mobile app should pass session_id in Header: X-Session-Id (or Bearer token / query param)
        $sessionId = $request->header('X-Session-Id')
            ?? $request->bearerToken()
            ?? $request->input('session_id');

        if (!$sessionId) {
            return response()->json([
                'status'      => false,
                'auto_logout' => true,
                'message'     => 'Session expired. Please login again.',
            ], 401);
        }

        $session = UserSession::where('session_id', $sessionId)
            ->where('platform', 'mobile')
            ->first();

        if (!$session) {
            return response()->json([
                'status'      => false,
                'auto_logout' => true,
                'message'     => 'You have been automatically logged out because you exceeded the maximum limit of 2 active mobile devices.',
            ], 401);
        }

        if (!$session->last_activity || now()->diffInMinutes($session->last_activity) >= 1) {
            $session->update(['last_activity' => now()]);
        }

        return $next($request);
    }
}