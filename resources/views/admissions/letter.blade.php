<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Admission Letter {{ $letter->letter_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; line-height: 1.6; }
        .header { text-align: center; border-bottom: 1px solid #444; padding-bottom: 14px; margin-bottom: 28px; }
        .letterhead { white-space: pre-line; }
        .date { text-align: right; }
        .letter-body { white-space: pre-line; }
        .signature { margin-top: 48px; }
    </style>
</head>
<body>
    <div class="header">
        @if ($logoDataUri !== null)
            <img src="{{ $logoDataUri }}" alt="Academy logo" style="max-height: 80px; max-width: 180px;">
        @endif
        <h1>{{ $academy?->name ?? config('app.name') }}</h1>
        @if ($academy?->letterhead)
            <div class="letterhead">{{ $academy->letterhead }}</div>
        @endif
        <div>{{ $academy?->address }}</div>
        <div>{{ $academy?->phone }} {{ $academy?->email }}</div>
    </div>

    <p class="date">{{ $letter->issued_at->format('F j, Y') }}</p>
    <p>Letter reference: {{ $letter->letter_number }}</p>
    <p>{{ $application->applicant->first_name }} {{ $application->applicant->last_name }}</p>
    <p>Dear {{ $application->applicant->first_name }},</p>
    <h2>Offer of Admission</h2>
    <p class="letter-body">{{ $letterBody }}</p>
    <p>Your application reference is {{ $application->application_number }}.</p>
    <p>Please contact the academy using the details above if you need assistance.</p>
    <div class="signature">
        <p>Yours sincerely,</p>
        <p>{{ $signatoryName }}<br>{{ $signatoryTitle }}</p>
    </div>
</body>
</html>
