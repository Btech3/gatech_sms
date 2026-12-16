<?php

namespace App\Services\Admissions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class TurnstileCaptchaVerifier
{
    public function verify(string $token, ?string $ipAddress): void
    {
        $secret = config('services.turnstile.secret_key');
        $siteKey = config('services.turnstile.site_key');
        $expectedHostname = config('services.turnstile.expected_hostname');
        $expectedAction = config('services.turnstile.expected_action');

        abort_unless(
            is_string($secret)
                && $secret !== ''
                && is_string($siteKey)
                && $siteKey !== ''
                && is_string($expectedHostname)
                && $expectedHostname !== ''
                && is_string($expectedAction)
                && $expectedAction !== '',
            503,
            'Public admissions bot protection is not configured.',
        );

        $payload = [
            'secret' => $secret,
            'response' => $token,
        ];

        if ($ipAddress !== null) {
            $payload['remoteip'] = $ipAddress;
        }

        try {
            $response = Http::asForm()
                ->connectTimeout(3)
                ->timeout(5)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', $payload);
        } catch (ConnectionException $exception) {
            report($exception);
            abort(503, 'Public admissions bot protection is temporarily unavailable.');
        }

        if (! $response->successful()) {
            abort(503, 'Public admissions bot protection is temporarily unavailable.');
        }

        $hostname = $response->json('hostname');
        $action = $response->json('action');
        if (
            $response->json('success') !== true
            || ! is_string($hostname)
            || strcasecmp($hostname, $expectedHostname) !== 0
            || ! is_string($action)
            || ! hash_equals($expectedAction, $action)
        ) {
            throw ValidationException::withMessages([
                'captcha_token' => ['The CAPTCHA response could not be verified.'],
            ]);
        }
    }
}
