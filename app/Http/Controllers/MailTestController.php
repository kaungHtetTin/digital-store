<?php

namespace App\Http\Controllers;

use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Throwable;

class MailTestController extends Controller
{
    public function send(Request $request): JsonResponse
    {
        ShopController::permit($request, ['super_admin']);
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verify your email before sending a test message.');
        $request->validate(['to' => 'prohibited', 'email' => 'prohibited', 'subject' => 'prohibited', 'body' => 'prohibited']);
        $target = (string) $request->user()->id;
        Settings::audit('mail.test.requested', $target);

        try {
            $name = Settings::storeName();
            Mail::raw($name." mail configuration test.\n\nThis message was requested from your administrator account. Receiving it confirms delivery of this test only.", fn ($message) => $message->to($request->user()->email)->subject($name.' mail configuration test'));
        } catch (Throwable) {
            Settings::audit('mail.test.failed', $target);

            return response()->json(['message' => 'The mail test failed. Ask your hosting administrator to check the mail configuration.'], 503);
        }

        Settings::audit('mail.test.submitted', $target);

        return response()->json(['message' => 'Test message submitted to the configured mail transport. Check your inbox and delivery logs; this does not confirm delivery.']);
    }
}
