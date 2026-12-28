<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\UserSession;
use App\Providers\UserLogServiceProvider;

class CheckSingleSession
{
    public function handle(Request $request, Closure $next)
    {
        $currentSessionId = session()->getId();
        
        if (Auth::guard('student')->check()) {
            $student = Auth::guard('student')->user();

            $session = UserSession::where('user_id', (string) $student->student_id)
                ->where('user_type', 'Student')
                ->where('platform', 'web')
                ->where('session_id', $currentSessionId)
                ->first();

            if (!$session) {
                UserLogServiceProvider::storelog($student->student_id, 'Student', 'auto logout (another web login)', 'Web');

                Auth::guard('student')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')
                    ->with('error', 'You have been automatically logged out because your account was logged in from another web browser.');
            }

            if (!$session->last_activity || now()->diffInMinutes($session->last_activity) >= 1) {
                $session->update(['last_activity' => now()]);
            }
        }

        return $next($request);
    }
}