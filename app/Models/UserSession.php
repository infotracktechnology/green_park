<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserSession extends Model
{

    public $table = 'user_sessions';

    protected $guarded = [];

    protected $casts = [
        'last_activity' => 'datetime',
    ];

    /**
     * Store new session and enforce limits:
     * Web = 1 active session, Mobile = 2 active sessions.
     * Returns true if an older session was auto-logged out.
     */
    public static function registerSession(
        string $userId,
        string $userType,
        string $platform,
        string $sessionId,
        ?string $deviceName = null,
        ?string $ipAddress = null,
        ?string $deviceId = null
    ): bool {
        $maxSessions = ($platform === 'mobile') ? 2 : 1;
        $autoLoggedOutOld = false;

        // If same mobile device logs in again, replace its own old session first
        if ($platform === 'mobile' && !empty($deviceId)) {
            self::where('user_id', $userId)
                ->where('user_type', $userType)
                ->where('platform', 'mobile')
                ->where('device_id', $deviceId)
                ->delete();
        }

        // Get active sessions (oldest first)
        $activeSessions = self::where('user_id', $userId)
            ->where('user_type', $userType)
            ->where('platform', $platform)
            ->orderBy('created_at', 'asc')
            ->get();

        // Remove oldest session(s) if limit reached
        if ($activeSessions->count() >= $maxSessions) {
            $removeCount = ($activeSessions->count() - $maxSessions) + 1;
            $idsToRemove = $activeSessions->take($removeCount)->pluck('id');

            self::whereIn('id', $idsToRemove)->delete();
            $autoLoggedOutOld = true;
        }

        // Save new active session
        self::create([
            'user_id'       => $userId,
            'user_type'     => $userType,
            'platform'      => $platform,
            'session_id'    => $sessionId,
            'device_id'     => $deviceId,
            'device_name'   => $deviceName,
            'ip_address'    => $ipAddress,
            'last_activity' => now(),
        ]);

        return $autoLoggedOutOld;
    }
}