<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Controller;
use App\Services\Email\EmailEventProcessor;
use App\Services\Email\SnsMessageVerifier;
use Aws\Sns\Exception\InvalidSnsMessageException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Public endpoint for Amazon SNS → SES events (configuration-set event destination).
 * Nothing is trusted until the SNS signature has been verified.
 */
class SesWebhookController extends Controller
{
    public function handle(Request $request, SnsMessageVerifier $verifier, EmailEventProcessor $processor)
    {
        try {
            $sns = $verifier->verify($request->getContent());
        } catch (InvalidSnsMessageException $exception) {
            Log::warning('Rejected SES webhook with an invalid SNS signature.', ['reason' => $exception->getMessage()]);

            return response()->json(['code' => 'INVALID_SNS_SIGNATURE', 'status' => false], 403);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['code' => 'INVALID_SNS_MESSAGE', 'message' => $exception->getMessage(), 'status' => false], 400);
        }

        $type = $sns['Type'] ?? '';
        if ($type === 'SubscriptionConfirmation') {
            // SubscribeURL is covered by the verified signature; still require Amazon's host.
            $url = (string) ($sns['SubscribeURL'] ?? '');
            $host = (string) parse_url($url, PHP_URL_HOST);
            if (! str_starts_with($url, 'https://') || ! preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/', $host)) {
                return response()->json(['code' => 'INVALID_SUBSCRIBE_URL', 'status' => false], 400);
            }
            $confirmed = Http::timeout(10)->get($url)->successful();
            Log::info('SES SNS subscription confirmation.', ['topic' => $sns['TopicArn'] ?? null, 'confirmed' => $confirmed]);

            return response()->json(['status' => $confirmed], $confirmed ? 200 : 502);
        }

        if ($type === 'Notification') {
            $event = json_decode((string) ($sns['Message'] ?? ''), true);
            if (is_array($event)) {
                $processor->process((string) $sns['MessageId'], $event);
            }
        }

        // UnsubscribeConfirmation and anything else: acknowledged, nothing to do.
        return response()->json(['status' => true]);
    }
}
