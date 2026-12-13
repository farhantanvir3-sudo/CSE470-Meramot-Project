<?php

namespace App\Http\Controllers;

use App\Services\RealtimeBroadcastService;
use Illuminate\Http\Request;

class RealtimeAuthController extends Controller
{
    public function authenticate(Request $request, RealtimeBroadcastService $realtime)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'channel_name' => 'required|string|max:200',
            'socket_id' => 'required|string|max:80',
        ]);

        $authJson = $realtime->authorizeChannel(
            $user,
            (string) $validated['channel_name'],
            (string) $validated['socket_id']
        );

        if ($authJson === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response($authJson, 200, ['Content-Type' => 'application/json']);
    }
}
