<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Please try again — PITFR-RMS</title>
    <link rel="icon" type="image/png" href="{{ asset('images/PIT-LOGO.png') }}">
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f8fafc; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: #0f172a; padding: 16px; }
        .card { max-width: 420px; width: 100%; background: #fff; border: 1px solid #e2e8f0; border-radius: 24px; padding: 28px; text-align: center; box-shadow: 0 1px 2px rgba(15, 23, 42, .05); }
        img { width: 56px; height: 56px; object-fit: contain; }
        h1 { font-size: 18px; margin: 12px 0 6px; }
        p { font-size: 14px; color: #475569; line-height: 1.5; margin: 0; }
        .actions { margin-top: 20px; display: flex; gap: 8px; justify-content: center; flex-wrap: wrap; }
        a, button { font: inherit; font-size: 14px; font-weight: 600; border-radius: 12px; padding: 10px 16px; text-decoration: none; cursor: pointer; }
        .primary { background: #059669; color: #fff; border: 0; }
        .secondary { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
    </style>
</head>
<body>
    {{-- FIX-04: shown instead of the generic "Oops! 405" page, e.g. when the host's security check reloads a form as a plain page. --}}
    <div class="card">
        <img src="{{ asset('images/PIT-LOGO.png') }}" alt="">
        <h1>This action needs to be sent again</h1>
        <p>The page was reloaded before the action finished, for example by a security check. Nothing was changed. Go back and try the action again.</p>
        <div class="actions">
            <button type="button" class="secondary" onclick="history.back()">Go back</button>
            <a class="primary" href="{{ url('/') }}">Go to home</a>
        </div>
    </div>
</body>
</html>
