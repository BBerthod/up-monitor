<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Rules\SafeUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:2000', new SafeUrl],
            'keys' => 'required|array',
            'keys.p256dh' => 'required|string|max:255',
            'keys.auth' => 'required|string|max:255',
        ]);

        // An endpoint names a browser, not an account, and is stored once: two
        // accounts used in the same browser send the same one, and the browser
        // follows the account that subscribed last. Knowing the URL is not enough
        // to take it over, though: another account must send the subscription's
        // own keys, which only that browser holds (the auth secret never leaves
        // it but for this server). Otherwise anyone holding the URL could silently
        // cut another account off from its alerts.
        $existing = PushSubscription::where('endpoint', $validated['endpoint'])->first();

        if ($existing !== null
            && (int) $existing->user_id !== (int) $request->user()->id
            && ! (hash_equals($existing->p256dh, $validated['keys']['p256dh'])
                && hash_equals($existing->auth, $validated['keys']['auth']))) {
            return response()->json(['message' => 'Subscription could not be saved.'], 409);
        }

        PushSubscription::updateOrCreate(
            ['endpoint' => $validated['endpoint']],
            [
                'user_id' => $request->user()->id,
                'p256dh' => $validated['keys']['p256dh'],
                'auth' => $validated['keys']['auth'],
            ]
        );

        return response()->json(['message' => 'Subscription saved.'], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['endpoint' => 'required|url']);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint', $validated['endpoint'])
            ->delete();

        return response()->json(['message' => 'Subscription removed.']);
    }
}
