{{-- DEC15-005: shown after a successful resubmission. The applicant is not signed in. --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow"><title>Document submitted - PITFR</title>@if (!app()->runningUnitTests()) @vite(['resources/css/app.css']) @endif</head>
<body class="min-h-screen bg-slate-950 p-6 text-slate-900"><main class="mx-auto mt-16 max-w-md rounded-3xl bg-white p-8 shadow-2xl" data-verification-resubmitted>
    <p class="text-xs font-semibold uppercase tracking-[0.3em] text-emerald-600">Account Verification</p>
    <h1 class="mt-3 text-3xl font-semibold">Document submitted</h1>
    <p class="mt-3 text-sm text-slate-600">Thank you, {{ $applicantName }}. Your replacement document was received and your account is back to <strong>Pending Verification</strong>.</p>
    <p class="mt-3 text-sm text-slate-600">The Supply Office will review it. We will email you the result. You can sign in once your account is approved.</p>
    <a href="{{ route('login') }}" class="mt-6 block text-center text-sm font-semibold text-emerald-700">Back to login</a>
</main></body></html>
