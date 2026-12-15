<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify email - PITFR</title>
    @if (!app()->runningUnitTests())
        @vite(['resources/css/app.css'])
    @endif
</head>
<body class="min-h-screen bg-slate-950 p-6 text-slate-900">
    {{-- DEC15-001: email verification (proves the address) is separate from Account Verification. --}}
    <main class="mx-auto mt-16 max-w-md rounded-3xl bg-white p-8 shadow-2xl">
        <p class="text-xs font-semibold uppercase tracking-[0.3em] text-emerald-600">Email verification</p>
        <h1 class="mt-3 text-3xl font-semibold">Check your inbox</h1>
        <p class="mt-3 text-sm text-slate-600">Enter the six-digit code sent to <strong class="break-all">{{ $email }}</strong>.</p>
        <p class="mt-2 text-xs text-slate-500" data-otp-expiry>
            @if($expired)
                Your code has expired or can no longer be used. Request a new code below.
            @else
                The code is valid for {{ $codeMinutes }} minutes{{ $expiresAt ? ' (until ' . $expiresAt->format('g:i A') . ')' : '' }} and can be used once. {{ $attemptsLeft }} {{ $attemptsLeft === 1 ? 'attempt' : 'attempts' }} left.
            @endif
        </p>
        @if(session('status'))<p class="mt-4 rounded-xl bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ session('status') }}</p>@endif
        @error('otp')<p id="otp_error" class="mt-4 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        <form method="POST" action="{{ route('register.verify.post') }}" class="mt-6 space-y-4">
            @csrf
            <input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autofocus autocomplete="one-time-code" @error('otp') aria-invalid="true" aria-describedby="otp_error" @enderror class="w-full rounded-2xl border @error('otp') border-red-500 @else border-slate-300 @enderror px-4 py-3 text-center text-2xl tracking-[0.5em]" aria-label="Verification code">
            <button class="w-full rounded-2xl bg-emerald-600 px-4 py-3 font-semibold text-white">Verify email</button>
        </form>
        <form method="POST" action="{{ route('register.verify.resend') }}" class="mt-3 text-center">
            @csrf
            <button class="text-sm font-semibold text-emerald-700 disabled:cursor-not-allowed disabled:text-slate-400" data-resend-button data-wait="{{ $resendWait }}" @disabled($resendWait > 0)>
                Send a new code<span data-resend-countdown>@if($resendWait > 0) (in {{ $resendWait }}s)@endif</span>
            </button>
        </form>
        <p class="mt-6 border-t border-slate-200 pt-4 text-xs leading-relaxed text-slate-500">
            Never share this code. PITFR staff will never ask for it. If the email does not arrive, check your Spam folder.
            After your email is verified, PIT student, faculty and staff accounts are reviewed by the Supply Office (Account Verification) before PIT privileges apply.
        </p>
        <p class="mt-3 text-center text-xs text-slate-500">Wrong email address? <a href="{{ route('register') }}" class="font-semibold text-emerald-700 underline">Register again with the correct one</a>.</p>
    </main>
    <script>
        (function () {
            var button = document.querySelector('[data-resend-button]');
            if (!button) return;
            var wait = parseInt(button.dataset.wait || '0', 10);
            var label = button.querySelector('[data-resend-countdown]');
            if (wait <= 0) return;
            var timer = setInterval(function () {
                wait -= 1;
                if (wait <= 0) {
                    clearInterval(timer);
                    button.disabled = false;
                    label.textContent = '';
                    return;
                }
                label.textContent = ' (in ' + wait + 's)';
            }, 1000);
        })();
    </script>
</body>
</html>
