<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Support\WebPush\WebPushSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The devices of the logged-in user that receive push. Everything is limited to their own rows; the endpoint is the identity of a device. */
class PushSubscriptionController extends Controller
{
    /** Register (or refresh) this device. A device that was another user's before (a shared phone) becomes this user's. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'in:aes128gcm,aesgcm'],
        ]);

        $device = PushSubscription::updateOrCreate(['endpoint_hash' => PushSubscription::hash($data['endpoint'])], [
            'user_id' => $request->user()->getKey(), 'endpoint' => $data['endpoint'], 'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'],
            'content_encoding' => $data['contentEncoding'] ?? 'aes128gcm', 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        return response()->json(['id' => $device->id, 'devices' => $request->user()->pushSubscriptions()->count()], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:2000']]);

        $request->user()->pushSubscriptions()->where('endpoint_hash', PushSubscription::hash($data['endpoint']))->delete();

        return response()->json(['devices' => $request->user()->pushSubscriptions()->count()]);
    }

    /** "Send me a test": proves the whole chain on this device. */
    public function test(Request $request, WebPushSender $sender): JsonResponse
    {
        abort_unless($sender->configured(), 404);

        $sent = 0;
        foreach ($request->user()->pushSubscriptions()->get() as $device) {
            $sent += $sender->send($device, [
                'title' => __('notifications.push.test_title'), 'body' => __('notifications.push.test_body'), 'url' => route('home', absolute: false), 'tag' => 'test',
            ]) ? 1 : 0;
        }

        return response()->json(['sent' => $sent]);
    }
}
