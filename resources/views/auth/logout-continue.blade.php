<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Signing out — PITFR-RMS</title>
    <link rel="icon" type="image/png" href="{{ asset('images/PIT-LOGO.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="flex min-h-screen items-center justify-center bg-slate-50 px-4">
    {{-- FIX-04: sends the normal POST + CSRF logout (never a GET logout). --}}
    <form id="logout-continue" method="POST" action="{{ route('logout') }}" class="w-full max-w-sm rounded-3xl border border-slate-200 bg-white p-6 text-center shadow-sm">
        @csrf
        <img src="{{ asset('images/PIT-LOGO.png') }}" alt="" class="mx-auto h-14 w-14 object-contain">
        <h1 class="mt-3 text-lg font-semibold text-slate-900">Signing you out…</h1>
        <p class="mt-1 text-sm text-slate-600">If nothing happens, select the button below.</p>
        <button type="submit" class="mt-4 w-full rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700">Log out</button>
    </form>
    <script>document.getElementById('logout-continue').submit();</script>
</body>
</html>
