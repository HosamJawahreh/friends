<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserDeviceSession;
use Illuminate\Support\Facades\DB;

class UserDeviceSessions
{
    public function register(User $user, string $sessionId): bool
    {
        $now = now();
        $activeSince = $now->copy()->subMinutes((int) config('session.lifetime'));
        $sessionIdHash = hash('sha256', $sessionId);

        return DB::transaction(function () use ($user, $sessionIdHash, $now, $activeSince): bool {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            UserDeviceSession::query()
                ->where('user_id', $lockedUser->id)
                ->where('last_activity_at', '<', $activeSince)
                ->delete();

            $existingSession = UserDeviceSession::query()
                ->where('session_id_hash', $sessionIdHash)
                ->first();

            if ($existingSession !== null) {
                if ($existingSession->user_id !== $lockedUser->id) {
                    return false;
                }

                $existingSession->update(['last_activity_at' => $now]);

                return true;
            }

            $activeSessionCount = UserDeviceSession::query()
                ->where('user_id', $lockedUser->id)
                ->where('last_activity_at', '>=', $activeSince)
                ->count();

            if ($activeSessionCount >= $lockedUser->device_limit) {
                return false;
            }

            UserDeviceSession::query()->create([
                'user_id' => $lockedUser->id,
                'session_id_hash' => $sessionIdHash,
                'last_activity_at' => $now,
            ]);

            return true;
        });
    }

    public function refresh(User $user, string $sessionId): bool
    {
        return UserDeviceSession::query()
            ->where('user_id', $user->id)
            ->where('session_id_hash', hash('sha256', $sessionId))
            ->update(['last_activity_at' => now()]) === 1;
    }

    public function remove(User $user, string $sessionId): void
    {
        UserDeviceSession::query()
            ->where('user_id', $user->id)
            ->where('session_id_hash', hash('sha256', $sessionId))
            ->delete();
    }

    public function removeById(User $user, int $deviceSessionId): void
    {
        UserDeviceSession::query()
            ->whereKey($deviceSessionId)
            ->where('user_id', $user->id)
            ->delete();
    }

    public function removeAll(User $user): void
    {
        UserDeviceSession::query()
            ->where('user_id', $user->id)
            ->delete();
    }

    public function removeOtherSessions(User $user, string $currentSessionId): void
    {
        UserDeviceSession::query()
            ->where('user_id', $user->id)
            ->where('session_id_hash', '!=', hash('sha256', $currentSessionId))
            ->delete();
    }

    public function replaceSessionId(User $user, string $oldSessionId, string $newSessionId): bool
    {
        $updated = UserDeviceSession::query()
            ->where('user_id', $user->id)
            ->where('session_id_hash', hash('sha256', $oldSessionId))
            ->update([
                'session_id_hash' => hash('sha256', $newSessionId),
                'last_activity_at' => now(),
            ]);

        return $updated === 1 || $this->register($user, $newSessionId);
    }
}
