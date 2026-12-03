<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademyProfile;
use App\Models\Application;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Admissions\ApplicationService;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\CampusAccess;
use App\Services\Finance\CourseFeeQuote;
use Dompdf\Dompdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AdmissionLetterController extends Controller
{
    public function download(
        Request $request,
        Application $application,
        CampusAccess $campusAccess,
        AuditLogger $auditLogger,
        ApplicationService $applications,
        CourseFeeQuote $feeQuotes,
    ): Response {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        if (! $actor->isBootstrapAdministrator() && $application->campus_id !== null) {
            $campusAccess->findFor($actor, $application->campus_id);
        }

        abort_unless(
            in_array($application->status, [Application::STATUS_ACCEPTED, Application::STATUS_ADMITTED], true),
            409,
            'An admission letter is available only for accepted or admitted applications.',
        );
        $application->loadMissing(['applicant', 'course', 'intake', 'campus', 'admissionLetter']);
        abort_unless($application->course !== null, 409, 'The application has no course assigned.');
        $isReprint = $application->admissionLetter !== null;
        $letter = $applications->issueLetter($application);
        $feeQuote = $feeQuotes->forCourse($application->course, $application->intake_id);
        $academy = AcademyProfile::query()->first();
        $logoDataUri = null;
        if ($academy?->logo_path !== null && Storage::disk('public')->exists($academy->logo_path)) {
            $logoContents = Storage::disk('public')->get($academy->logo_path);
            $logoMimeType = Storage::disk('public')->mimeType($academy->logo_path);
            $logoDataUri = 'data:'.$logoMimeType.';base64,'.base64_encode($logoContents);
        }
        $settings = SystemSetting::query()
            ->whereIn('key', [
                'document.letter_template',
                'admissions.reporting_instructions',
                'admissions.signatory_name',
                'admissions.signatory_title',
            ])
            ->get(['key', 'value'])
            ->mapWithKeys(fn (SystemSetting $setting): array => [$setting->key => $setting->value]);
        $startDate = $application->intake?->starts_on?->format('F j, Y') ?? 'To be confirmed';
        $feesSummary = $feeQuote === null
            ? 'To be confirmed by the Finance Office'
            : $feeQuote['currency'].' '.$feeQuote['total_amount'];
        $letterBody = $settings->get('document.letter_template') ?: 'We are pleased to confirm your admission to {course_name} for the {intake_name} intake at {campus_name}. Your programme starts on {start_date}. The current mandatory fees are {fees_summary}. {reporting_instructions}';
        $letterBody = str_replace(
            [
                '{academy_name}',
                '{applicant_name}',
                '{application_number}',
                '{course_name}',
                '{intake_name}',
                '{campus_name}',
                '{start_date}',
                '{fees_summary}',
                '{reporting_instructions}',
            ],
            [
                $academy?->name ?? config('app.name'),
                $application->applicant->first_name.' '.$application->applicant->last_name,
                $application->application_number,
                $application->course->name,
                $application->intake?->name ?? 'selected intake',
                $application->campus?->name ?? ($academy?->name ?? config('app.name')),
                $startDate,
                $feesSummary,
                $settings->get('admissions.reporting_instructions') ?: 'Please contact the academy for enrolment instructions.',
            ],
            $letterBody,
        );

        $pdf = new Dompdf;
        $pdf->loadHtml(view('admissions.letter', [
            'academy' => $academy,
            'application' => $application,
            'letter' => $letter,
            'logoDataUri' => $logoDataUri,
            'letterBody' => $letterBody,
            'signatoryName' => $settings->get('admissions.signatory_name') ?: 'Admissions Officer',
            'signatoryTitle' => $settings->get('admissions.signatory_title') ?: 'Admissions Office',
        ])->render());
        $pdf->setPaper('A4');
        $pdf->render();

        $auditLogger->record(
            $actor,
            'Admissions',
            $isReprint ? 'admission_letter_reprinted' : 'admission_letter_generated',
            'admission_letter',
            $letter->id,
            afterValues: ['application_id' => $application->id],
            request: $request,
        );

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="admission-'.$letter->letter_number.'.pdf"',
        ]);
    }
}
