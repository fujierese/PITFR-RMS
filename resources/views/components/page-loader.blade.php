{{--
    FIX-04: PITFR's own full-page loading screen ("Please wait... Preparing your experience").
    Shown only while a marked form is being sent (login, logout, reservation submission);
    it hides itself when the page is shown again (back/forward, validation error reload)
    and after a safety timeout, so it can never stay on screen.
    Note: the "Please wait while your request is being verified..." screen is the web
    host's Imunify360 security check, not PITFR, and cannot be changed from the app.
--}}
<div id="pitfr-page-loader" class="pointer-events-none fixed inset-0 z-[9999] hidden items-center justify-center bg-white/90 backdrop-blur-sm" role="status" aria-live="polite" aria-hidden="true">
    <div class="flex flex-col items-center gap-4 px-6 text-center">
        <img src="{{ asset('images/PIT-LOGO.png') }}" alt="" class="h-16 w-16 object-contain" width="64" height="64">
        <div class="h-9 w-9 animate-spin rounded-full border-4 border-emerald-100 border-t-emerald-600" aria-hidden="true"></div>
        <div>
            <p class="text-base font-semibold text-slate-900">Please wait...</p>
            <p class="mt-0.5 text-sm text-slate-500">Preparing your experience</p>
        </div>
    </div>
</div>
@once
    <script>
        (function () {
            var loader = document.getElementById('pitfr-page-loader');
            if (!loader) return;
            var timer = null;
            function show() {
                loader.classList.remove('hidden');
                loader.classList.add('flex');
                loader.setAttribute('aria-hidden', 'false');
                clearTimeout(timer);
                timer = setTimeout(hide, 20000); // never stays forever
            }
            function hide() {
                loader.classList.add('hidden');
                loader.classList.remove('flex');
                loader.setAttribute('aria-hidden', 'true');
                clearTimeout(timer);
            }
            window.pitfrPageLoader = { show: show, hide: hide };
            // User-submitted forms marked with data-page-loader (after browser validation passes).
            document.addEventListener('submit', function (event) {
                var form = event.target;
                if (form && form.matches && form.matches('[data-page-loader]') && !event.defaultPrevented) {
                    show();
                }
            });
            // Forms sent by script (e.g. after a confirmation dialog) bypass the submit event.
            var nativeSubmit = HTMLFormElement.prototype.submit;
            HTMLFormElement.prototype.submit = function () {
                if (this.matches('[data-page-loader]')) show();
                return nativeSubmit.call(this);
            };
            // Returning to the page (back button, bfcache) or a failed request: hide it.
            window.addEventListener('pageshow', hide);
        })();
    </script>
@endonce
