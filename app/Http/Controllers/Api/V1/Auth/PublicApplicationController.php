<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\StorePublicApplicationRequest;
use App\Models\Application;
use App\Models\Intake;
use App\Models\User;
use App\Notifications\PublicApplicationVerificationNotification;
use App\Services\Admissions\ApplicationService;
use App\Services\Admissions\TurnstileCaptchaVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;

class PublicApplicationController extends Controller
{
    public function config(): JsonResponse
    {
        $privacyNoticeUrl = config('app.privacy_notice_url');
        $privacyNoticeVersion = config('app.privacy_notice_version');
        $siteKey = config('services.turnstile.site_key');
        $expectedHostname = config('services.turnstile.expected_hostname');

        abort_unless(
            is_string($privacyNoticeUrl)
                && filter_var($privacyNoticeUrl, FILTER_VALIDATE_URL) !== false
                && parse_url($privacyNoticeUrl, PHP_URL_SCHEME) === 'https'
                && is_string($privacyNoticeVersion)
                && $privacyNoticeVersion !== ''
                && is_string($siteKey)
                && $siteKey !== ''
                && is_string($expectedHostname)
                && $expectedHostname !== '',
            503,
            'Public admissions configuration is incomplete.',
        );

        return response()->json([
            'data' => [
                'privacy_notice_url' => $privacyNoticeUrl,
                'privacy_notice_version' => $privacyNoticeVersion,
                'turnstile_site_key' => $siteKey,
                'turnstile_action' => config('services.turnstile.expected_action'),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(
        StorePublicApplicationRequest $request,
        ApplicationService $applications,
        TurnstileCaptchaVerifier $captcha,
    ): JsonResponse {
        $privacyNoticeUrl = config('app.privacy_notice_url');
        $privacyNoticeVersion = config('app.privacy_notice_version');

        abort_unless(
            is_string($privacyNoticeUrl)
                && filter_var($privacyNoticeUrl, FILTER_VALIDATE_URL) !== false
                && parse_url($privacyNoticeUrl, PHP_URL_SCHEME) === 'https'
                && is_string($privacyNoticeVersion)
                && $privacyNoticeVersion !== '',
            503,
            'Public admissions privacy information is not configured.',
        );

        $attributes = $request->validated();
        $captcha->verify($attributes['captcha_token'], $request->ip());

        $intake = Intake::query()->findOrFail($attributes['intake_id']);
        $submission = $applications->createPublic(
            $this->publicActor(),
            $intake,
            Arr::only($attributes, [
                'intake_id',
                'course_id',
                'first_name',
                'last_name',
                'email',
                'phone',
                'date_of_birth',
                'guardian_name',
                'guardian_phone',
                'previous_qualification',
            ]),
            $request,
            $privacyNoticeVersion,
        );
        $application = $submission['application'];
        $verificationUrl = route('api.v1.auth.admissions.public.verify-email', [
            'application' => $application->application_number,
            'token' => $submission['verification_token'],
        ]);

        Notification::route('mail', $application->applicant->email)
            ->notify(new PublicApplicationVerificationNotification(
                $application->public_reference,
                $verificationUrl,
            ));

        return response()->json([
            'message' => 'Application received. Check your email to verify the address and view its status.',
            'verification_required' => true,
        ], 202);
    }

    public function verifyEmail(
        Request $request,
        Application $application,
        ApplicationService $applications,
    ): JsonResponse {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:32', 'max:128'],
        ]);

        $applications->verifyPublicEmail($application, $validated['token'], $request);

        return response()->json([
            'message' => 'Email address verified. You can now check your application status.',
        ])->header('Cache-Control', 'no-store, private');
    }

    public function showEmailVerification(Request $request, Application $application): Response
    {
        $token = $request->query('token');
        $storedTokenHash = $application->public_email_verification_token_hash;
        $expiresAt = $application->public_email_verification_expires_at;
        abort_unless(
            is_string($token)
                && strlen($token) >= 32
                && strlen($token) <= 128
                && is_string($storedTokenHash)
                && hash_equals($storedTokenHash, hash('sha256', $token))
                && $expiresAt !== null
                && ! $expiresAt->isPast()
                && $application->public_email_verified_at === null,
            404,
        );

        return response()->view('admissions.verify-email', [
            'applicationReference' => $application->application_number,
            'token' => $token,
        ], 200, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function status(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'application_reference' => ['required', 'string', 'max:32'],
            'email' => ['required', 'email', 'max:255'],
        ]);

        $application = Application::query()
            ->where('public_reference', $validated['application_reference'])
            ->whereNotNull('public_email_verified_at')
            ->whereHas('applicant', fn ($query) => $query->where('email', mb_strtolower(trim($validated['email']))))
            ->firstOrFail();

        return response()->json([
            'data' => [
                'application_reference' => $application->public_reference,
                'status' => $application->status === Application::STATUS_SUBMITTED
                    ? 'new'
                    : $application->status,
                'submitted_at' => $application->submitted_at,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    private function publicActor(): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Public admissions',
            'email' => 'public-admissions@localhost',
        ]);

        return $user;
    }
}
