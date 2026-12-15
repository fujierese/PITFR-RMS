{{-- DEC15-005: Secure Document Resubmission (reached only through the emailed single-use link; no sign-in). --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">
    <title>Submit a replacement document - PITFR</title>
    @if (!app()->runningUnitTests()) @vite(['resources/css/app.css']) @endif
</head>
<body class="min-h-screen bg-slate-950 p-4 text-slate-900 sm:p-6">
<main class="mx-auto mt-8 max-w-2xl rounded-3xl bg-white p-6 shadow-2xl sm:mt-16 sm:p-8" data-verification-resubmit>
    <p class="text-xs font-semibold uppercase tracking-[0.3em] text-emerald-600">Account Verification</p>
    <h1 class="mt-3 text-2xl font-semibold sm:text-3xl">Submit a replacement document</h1>
    <p class="mt-3 text-sm text-slate-600">Hello {{ $applicantName }}. Your PITFR-RMS account is <strong>still pending verification</strong>, so you cannot sign in yet. Upload your replacement document below and the Supply Office will review it.</p>

    @if ($status === 'documents_requested' && $reason)
        <div class="mt-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" data-resubmit-reason>
            <p class="font-semibold">Why another document is needed</p>
            <p class="mt-1">{{ $reason }}</p>
        </div>
    @elseif ($status === 'rejected' && $reason)
        <div class="mt-5 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" data-resubmit-reason>
            <p class="font-semibold">Reason given by the Supply Office</p>
            <p class="mt-1">{{ $reason }}</p>
        </div>
    @endif

    @if ($errors->any())
        <div class="mt-5 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('verification.resubmit.store', $token) }}" enctype="multipart/form-data" class="mt-6 space-y-4">
        @csrf
        <div>
            <label for="r_requestor_type" class="mb-1 block text-sm font-semibold text-slate-700">I am a</label>
            <select id="r_requestor_type" name="requestor_type" data-verification-type class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
                @foreach (\App\Models\User::CLAIMABLE_REQUESTOR_TYPES as $type)
                    <option value="{{ $type }}" @selected(old('requestor_type', $claimedType) === $type)>{{ $type === 'outsider' ? 'Outsider / Guest' : ucfirst($type) }}</option>
                @endforeach
            </select>
        </div>
        @include('partials.verification-fields', ['prefix' => 'resubmit_v', 'selectedType' => old('requestor_type', $claimedType), 'inputClass' => 'w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm', 'labelClass' => 'mb-1 block text-sm font-semibold text-slate-700', 'hintClass' => 'mt-1 text-xs text-slate-500'])
        <button type="submit" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 font-semibold text-white hover:bg-emerald-700">Submit replacement document</button>
    </form>
    <script>
        (function () {
            var select = document.querySelector('[data-verification-type]');
            var root = document.querySelector('[data-verification-fields="resubmit_v"]');
            if (!select || !root || !window.pitfrVerificationFields) return;
            var update = function () { window.pitfrVerificationFields(root, select.value); };
            select.addEventListener('change', update);
            update();
        })();
    </script>

    <p class="mt-5 text-xs text-slate-500">This secure link works once and expires {{ $expiresAt?->format('M j, Y g:i A') }}. Submitting does not verify your account; you can sign in after the Supply Office approves it.</p>
</main>
</body>
</html>
