<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * ابطال فوری توکن دستگاه جدید از طریق لینک امضاشدهٔ «من نبودم» در بله.
 */
class DeviceRevokeController extends Controller
{
    public function __invoke(Request $request, int $user, int $token): Response
    {
        $row = PersonalAccessToken::query()
            ->whereKey($token)
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user)
            ->first();

        $revoked = false;
        $deviceName = null;

        if ($row !== null) {
            $deviceName = $row->name;
            $row->delete();
            $revoked = true;
        }

        return response()->view('auth.device-revoked', [
            'revoked' => $revoked,
            'deviceName' => $deviceName,
        ]);
    }
}
