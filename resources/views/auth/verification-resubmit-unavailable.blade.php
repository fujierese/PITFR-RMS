{{-- DEC15-005: expired, used, replaced or unknown resubmission link (one answer for all). --}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow"><title>Link not available - PITFR</title>@if (!app()->runningUnitTests()) @vite(['resources/css/app.css']) @endif</head>
<body class="min-h-screen bg-slate-950 p-6 text-slate-900"><main class="mx-auto mt-16 max-w-md rounded-3xl bg-white p-8 shadow-2xl" data-verification-resubmit-unavailable>
    <p class="text-xs font-semibold uppercase tracking-[0.3em] text-emerald-600">Account Verification</p>
    <h1 class="mt-3 text-3xl font-semibold">This link is no longer available</h1>
    <p class="mt-3 text-sm text-slate-600">Document resubmission links work once and expire after {{ \App\Support\VerificationResubmission::LIFETIME_HOURS }} hours. This link has expired, was already used, or was replaced by a newer link.</p>
    <p class="mt-3 text-sm text-slate-600">If the Supply Office still needs a document from you, sign in with your email and password: we will email you a new secure link.</p>
    <a href="{{ route('login') }}" class="mt-6 block text-center text-sm font-semibold text-emerald-700">Go to login</a>
</main></body></html>
