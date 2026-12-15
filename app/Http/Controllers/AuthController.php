<?php
namespace App\Http\Controllers;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use App\Http\Requests\LoginRequest;
use App\Mail\RegistrationOtp;
use App\Models\AuditLog;
use App\Models\College;
use App\Models\Department;
use App\Notifications\PasswordChangedNotification;
use App\Support\AccountVerificationDocuments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use App\Models\User;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            return $this->redirectByRole(Auth::user()->role);
        }

        return view('auth.login');
    }

    public function login(LoginRequest $request)
    {
        $email = trim((string) $request->input('email', $request->input('username', '')));
        $accountKey = 'login:account:' . hash('sha256', mb_strtolower($email));
        $ipKey = 'login:ip:' . hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($accountKey, 5) || RateLimiter::tooManyAttempts($ipKey, 20)) {
            return back()
                ->withErrors(['email' => 'Too many login attempts. Please try again later.'])
                ->withInput($request->except('password'));
        }

        $credentials = [
            'username' => $email,
            'password' => $request->input('password'),
        ];

        $hasUsablePassword = User::query()
            ->where('username', $email)
            ->whereNotNull('password')
            ->exists();

        if (!$hasUsablePassword || !Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($accountKey, 60);
            RateLimiter::hit($ipKey, 60);
            return back()->withErrors(['email' => 'Invalid email or password.'])->withInput($request->except('password'));
        }

        RateLimiter::clear($accountKey);
        RateLimiter::clear($ipKey);
        $user = Auth::user();
        if ($user->is_active === false) {
            Auth::logout();
            return back()->withErrors(['email' => 'This account is deactivated. Contact an administrator.']);
        }
        if ($user->role === 'requestor' && in_array($user->requestor_type, ['student', 'faculty', 'staff', 'outsider'], true) && !$user->email_verified_at) {
            Auth::logout();
            $request->session()->put('registration_user_id', $user->id);
            return redirect()->route('register.verify');
        }
        // DEC15-005: an account that is not verified by the Supply Office cannot sign in.
        if ($user->isLoginBlockedByVerification()) {
            return $this->unverifiedLoginResponse($request, $user);
        }

        $request->session()->regenerate();
        return $this->redirectByRole(Auth::user()->role);
    }

    /**
     * DEC15-005: refuses sign-in for an unverified applicant. The identity is already proven
     * (password or Google), so an applicant asked for another document (or rejected) gets a
     * new secure resubmission link by email; a pending one is told to wait for the review.
     */
    private function unverifiedLoginResponse(Request $request, User $user)
    {
        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if (! in_array($user->verification_status, \App\Support\VerificationResubmission::OPEN_STATUSES, true)) {
            return redirect()->route('login')->withErrors(['email' => 'Your account is pending verification by the Supply Office. You can sign in after your account is approved; we will email you the result.']);
        }

        $recentlySent = $user->verification_resubmit_expires_at
            && $user->verification_resubmit_expires_at->copy()->subHours(\App\Support\VerificationResubmission::LIFETIME_HOURS)->gt(now()->subMinutes(10));
        if (! $recentlySent && ($url = \App\Support\VerificationResubmission::issue($user))) {
            try {
                $user->notify(new \App\Notifications\AccountVerificationDecision(
                    $user->verification_status === 'rejected' ? 'reject' : 'request_documents',
                    $user->verification_note,
                    $user->claimed_requestor_type,
                    $url,
                ));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return redirect()->route('login')->withErrors(['email' => $user->verification_status === 'rejected'
            ? 'Your account is not verified, so you cannot sign in. We emailed you a secure link to submit new documents.'
            : 'Your account is not verified yet, so you cannot sign in. The Supply Office needs another document; we emailed you a secure link to upload it.']);
    }

    public function showRegister(Request $request)
    {
        if (Auth::check()) return redirect()->route('home');
        return view('auth.register', [
            'colleges' => College::with('departments')->orderBy('name')->get(),
            'googleProfile' => $request->session()->get('google_registration_profile'),
            'googleType' => $request->session()->get('google_registration_type', 'student'),
            'verificationEnabled' => User::verificationEnabled(),
            'privacyConsentEnabled' => config('app.privacy_page') && \Illuminate\Support\Facades\Schema::hasColumn('users', 'privacy_accepted_at'),
            // D7: suggestions only; the category is a separate, verified field.
            'organizationSuggestions' => collect(AdminController::STAFF_DEPARTMENTS)
                ->merge(\App\Models\Department::query()->orderBy('name')->pluck('name'))
                ->merge(\App\Models\StudentOrganization::query()->where('is_active', true)->orderBy('name')->pluck('name'))
                ->filter()->unique()->values(),
            'idTypes' => User::VERIFICATION_ID_TYPES,
            // FIX-07: organizations offered for student officers and faculty advisers.
            'studentOrganizations' => \App\Models\StudentOrganization::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function redirectToGoogle(Request $request)
    {
        $clientId = (string) config('services.google.client_id');
        $clientSecret = (string) config('services.google.client_secret');
        if ($clientId === '' || $clientSecret === '' || str_starts_with($clientId, 'your-') || str_starts_with($clientSecret, 'your-')) {
            return redirect()->route('login')->withErrors([
                'google' => 'Google sign-in is not configured. Please use your PITFR account or contact an administrator.',
            ]);
        }

        $requestedType = strtolower((string) ($request->input('type', 'outsider')));
        $allowedTypes = ['student', 'faculty', 'outsider', 'clinic'];

        $request->validate(['type' => ['nullable', 'in:' . implode(',', $allowedTypes)]]);
        $request->session()->put('google_registration_type', in_array($requestedType, $allowedTypes, true) ? $requestedType : 'outsider');

        return Socialite::driver('google')->redirect();
    }

    public function handleGoogleCallback(Request $request)
    {
        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable) {
            return redirect()->route('login')->withErrors(['username' => 'Google authentication was not completed. Please try again.']);
        }

        $googleId = trim((string) ($googleUser->getId() ?? ''));
        $email = strtolower(trim((string) $googleUser->getEmail()));

        if ($googleId === '' || $email === '') {
            return redirect()->route('login')->withErrors(['username' => 'Google authentication could not be completed because the required account information was unavailable.']);
        }

        $googleProfile = $googleUser->user ?? [];
        $emailVerified = $googleProfile['email_verified'] ?? $googleProfile['verified_email'] ?? null;
        if ($emailVerified === null || filter_var($emailVerified, FILTER_VALIDATE_BOOLEAN) === false) {
            return redirect()->route('login')->withErrors(['username' => 'Your Google email address must be verified before you can continue.']);
        }

        $existing = User::where('google_id', $googleId)->first();
        if ($existing) {
            if (strtolower(trim((string) $existing->username)) !== $email) {
                return redirect()->route('login')->withErrors(['username' => 'Google authentication could not be completed because the account information does not match.']);
            }

            if (! $this->isGoogleEligibleRequestor($existing)) {
                return redirect()->route('login')->withErrors(['username' => 'This PITFR account cannot be linked to Google authentication. Please use the available account login method or contact the administrator.']);
            }

            if (! $existing->is_active) {
                return redirect()->route('login')->withErrors(['username' => 'This PITFR account is currently inactive. Please contact the appropriate administrator.']);
            }

            if ($existing->password === null) {
                return redirect()->route('login')->withErrors(['username' => 'This PITFR account must complete initial password setup before Google sign-in is available.']);
            }

            if ($existing->isLoginBlockedByVerification()) {
                return $this->unverifiedLoginResponse($request, $existing);
            }

            Auth::login($existing);
            return $this->redirectByRole($existing->role);
        }

        $existing = User::where('username', $email)->first();
        if ($existing) {
            if ($existing->google_id && $existing->google_id !== $googleId) {
                return redirect()->route('login')->withErrors(['username' => 'Google authentication could not be completed because of an account identity conflict. Please contact the administrator.']);
            }

            if (! $this->isGoogleEligibleRequestor($existing)) {
                $message = ($existing->role === 'requestor' && $existing->requestor_type === 'outsider')
                    ? 'This Google account cannot be linked to the existing PITFR account. Please use the available account login method or contact the administrator.'
                    : 'This PITFR account cannot be linked to Google authentication. Please use the available account login method or contact the administrator.';

                return redirect()->route('login')->withErrors(['username' => $message]);
            }

            if (! $existing->is_active) {
                return redirect()->route('login')->withErrors(['username' => 'This PITFR account is currently inactive. Please contact the appropriate administrator.']);
            }

            if ($existing->password === null) {
                return redirect()->route('login')->withErrors(['username' => 'This PITFR account must complete initial password setup before Google sign-in is available.']);
            }

            $existing->forceFill(['google_id' => $googleId, 'email_verified_at' => $existing->email_verified_at ?: now()])->save();
            if ($existing->isLoginBlockedByVerification()) {
                return $this->unverifiedLoginResponse($request, $existing);
            }
            Auth::login($existing);
            return $this->redirectByRole($existing->role);
        }

        $request->session()->put('google_registration_profile', [
            'google_id' => $googleId,
            'email' => $email,
            'first_name' => $googleProfile['given_name'] ?? '',
            'last_name' => $googleProfile['family_name'] ?? '',
            'name' => $googleUser->getName() ?: $email,
        ]);

        return redirect()->route('register');
    }

    public function showForgotPassword()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $username = strtolower(trim($data['email']));
        $user = User::query()->where('username', $username)->where('is_active', true)->first();

        if ($user) {
            try {
                Password::sendResetLink(['username' => $username]);
            } catch (\Throwable $exception) {
                Log::warning('Unable to deliver a password reset link.', [
                    'exception' => $exception::class,
                ]);
            }
        }

        return back()->with('status', 'If an active account matches that email address, a password reset link will be sent.');
    }

    public function showResetPassword(string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => request()->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'confirmed'],
        ]);
        $inactiveAccount = false;
        $changedUserId = null;
        $status = Password::reset(
            ['username' => strtolower(trim($data['email'])), 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation'), 'token' => $data['token']],
            function (User $user, string $password) use (&$inactiveAccount, &$changedUserId): void {
                DB::transaction(function () use ($user, $password, &$inactiveAccount, &$changedUserId): void {
                    $currentUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                    if (! $currentUser->is_active) {
                        $inactiveAccount = true;
                        return;
                    }

                    $wasPasswordless = $currentUser->password === null;
                    $currentUser->forceFill([
                        'password' => Hash::make($password),
                        'remember_token' => Str::random(60),
                    ])->save();
                    $currentUser->tokens()->delete();
                    if (config('session.driver') === 'database') {
                        DB::table(config('session.table', 'sessions'))
                            ->where('user_id', $currentUser->id)
                            ->delete();
                    }
                    AuditLog::create([
                        'actor_id' => null,
                        'target_user_id' => $currentUser->id,
                        'action' => $wasPasswordless ? 'password_setup_completed' : 'password_recovered',
                        'details' => $wasPasswordless
                            ? 'Initial password setup completed through the password broker.'
                            : 'Password recovered through the password broker.',
                        'old_values' => [],
                        'new_values' => [],
                    ]);
                    Password::broker()->deleteToken($currentUser);
                    $changedUserId = $currentUser->id;
                });
            }
        );

        if ($inactiveAccount) {
            return back()->withErrors(['email' => 'This account is inactive. Contact an administrator.']);
        }

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => __($status)]);
        }

        try {
            User::findOrFail($changedUserId)->notify(new PasswordChangedNotification());
        } catch (\Throwable $exception) {
            Log::warning('Unable to deliver password reset confirmation.', [
                'user_id' => $changedUserId,
                'exception' => $exception::class,
            ]);
        }

        return redirect()->route('login')->with('status', __($status));
    }

    public function register(Request $request)
    {
        $googleProfile = $request->session()->get('google_registration_profile');
        $isGoogleRegistration = is_array($googleProfile);
        if ($isGoogleRegistration) {
            $request->merge(['username' => strtolower(trim((string) ($googleProfile['email'] ?? '')))]);
        }

        $guestRegistration = User::verificationEnabled()
            && in_array((string) $request->input('requestor_type', 'outsider'), ['', 'outsider'], true);

        // DEC15-001: signing up again with an email address that was never verified continues
        // that pending registration (same account, new code) instead of creating a duplicate.
        $pendingAccount = $isGoogleRegistration ? null : User::query()
            ->where('username', strtolower(trim((string) $request->input('username', ''))))
            ->first();
        if ($pendingAccount && ! $pendingAccount->isAwaitingEmailVerification()) {
            $pendingAccount = null;
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'surname' => ['required', 'string', 'max:100'],
            'username' => ['required', 'email', 'max:50', Rule::unique('users', 'username')->ignore($pendingAccount?->id)],
            'password' => [$isGoogleRegistration ? 'nullable' : 'required', 'string', PasswordRule::defaults()],
            // DEC15-001: the mismatch is reported under the confirmation field itself.
            'password_confirmation' => [$isGoogleRegistration ? 'nullable' : 'required', 'same:password'],
            // QA-10: guests say which office, department or organization they represent and
            // its type; PIT members do not (their college and department are used).
            'office_or_organization' => [Rule::requiredIf($guestRegistration), 'nullable', 'string', 'max:191'],
            'organization_type' => [Rule::requiredIf($guestRegistration), 'nullable', 'string', Rule::in(User::ORGANIZATION_TYPES)],
            'organization_type_other' => [Rule::requiredIf(fn (): bool => $guestRegistration && $request->input('organization_type') === 'Other'), 'nullable', 'string', 'max:80'],
            // A.2: PIT members give their College and Department; outsiders do not.
            'college_id' => [
                Rule::requiredIf(fn (): bool => User::verificationEnabled()
                    && in_array($request->input('requestor_type'), ['student', 'faculty', 'staff'], true)
                    && College::query()->exists()),
                'nullable', 'integer', 'exists:colleges,id',
            ],
            'department_id' => [
                Rule::requiredIf(fn (): bool => User::verificationEnabled()
                    && in_array($request->input('requestor_type'), ['student', 'faculty', 'staff'], true)
                    && Department::query()->exists()),
                'nullable', 'integer', 'exists:departments,id',
            ],
            // FIX-02-DEC: required for every category, Philippine mobile format.
            'contact_number' => ['required', 'string', 'max:20', \App\Support\PhilippineMobile::rule()],
            // D4: claimed category; its documents are validated below.
            'requestor_type' => ['nullable', 'string', 'max:30'],
        ], [
            // DEC15-001: one clear message per field (shown under the field).
            'required' => 'This field is required.',
            'username.required' => 'This field is required.',
            'username.email' => 'Please enter a valid email address.',
            'username.max' => 'Please enter a valid email address.',
            'username.unique' => 'This email address is already registered.',
            'password.min' => 'Your password does not meet the required criteria.',
            'password.password.letters' => 'Your password does not meet the required criteria.',
            'password.password.mixed' => 'Your password does not meet the required criteria.',
            'password.password.numbers' => 'Your password does not meet the required criteria.',
            'password.password.symbols' => 'Your password does not meet the required criteria.',
            'password.password.uncompromised' => 'Your password does not meet the required criteria.',
            'password_confirmation.required' => 'This field is required.',
            'password_confirmation.same' => 'Password confirmation does not match.',
            'contact_number.required' => 'Contact Number is required.',
            'college_id.required' => 'Choose your college.',
            'department_id.required' => 'Choose your department.',
            'office_or_organization.required' => 'Enter your office, department or organization.',
            'organization_type.required' => 'Choose your organization type.',
            'organization_type.in' => 'Choose one of the listed organization types.',
            'organization_type_other.required' => 'Describe your organization type.',
        ]);

        // D6 / REG-06: the Privacy Notice must be accepted; the time is recorded.
        $privacyConsentEnabled = config('app.privacy_page') && \Illuminate\Support\Facades\Schema::hasColumn('users', 'privacy_accepted_at');
        if ($privacyConsentEnabled && ! $request->boolean('privacy_accepted')) {
            return back()
                ->withErrors(['privacy_accepted' => 'Please confirm that you have read the Privacy Notice.'])
                ->withInput($request->except(['password', 'password_confirmation', 'verification_id', 'verification_affiliation']));
        }

        // D4: the claimed category only applies once verified; anything unknown is an Outsider.
        $claimedType = AccountVerificationDocuments::normalizeType($data['requestor_type'] ?? null);
        $verificationEnabled = User::verificationEnabled();
        // Identity and Affiliation Verification: the documents for the account type are required
        // at sign-up. An email address (PIT or personal) never verifies an account by itself.
        if ($verificationEnabled) {
            $request->validate(AccountVerificationDocuments::rules($claimedType), AccountVerificationDocuments::messages());
        }

        // FIX-07: the same category-specific details as Edit User Account.
        $memberDetails = [];
        $orgClaim = false;
        if ($verificationEnabled && AccountVerificationDocuments::isMember($claimedType)) {
            $details = $request->validate([
                // DEC15-001: same Student ID format as Users Management (e.g. 23-0098-635).
                'school_id_number' => [Rule::requiredIf($claimedType === 'student'), 'nullable', 'string', 'max:50', 'regex:/^\d{2}-\d{4}-\d{3}$/'],
                'faculty_id' => [Rule::requiredIf($claimedType === 'faculty'), 'nullable', 'string', 'max:50', Rule::unique('users', 'faculty_id')],
                'staff_id' => ['nullable', 'string', 'max:50'],
                'position' => ['nullable', 'string', 'max:100'],
                // FIX-02-DEC: a student says whether they register as an organization representative.
                'org_representative' => [Rule::requiredIf($claimedType === 'student' && \App\Support\OrganizationAffiliation::enabled()), 'nullable', 'in:yes,no'],
                'faculty_adviser' => ['nullable', 'in:yes,no'],
                'adviser_organization_id' => [
                    Rule::requiredIf(fn (): bool => $claimedType === 'faculty' && $request->input('faculty_adviser') === 'yes'),
                    'nullable', 'integer', Rule::exists('student_organizations', 'id'),
                ],
            ], [
                'required' => 'This field is required.',
                'school_id_number.required' => 'This field is required.',
                'school_id_number.regex' => 'Please enter a valid Student ID.',
                'school_id_number.max' => 'Please enter a valid Student ID.',
                'faculty_id.required' => 'Enter your Faculty ID.',
                'faculty_id.unique' => 'This Faculty ID is already registered.',
                'adviser_organization_id.required' => 'Choose the student organization you advise.',
                'org_representative.required' => 'Say whether you are registering as a representative of a student organization.',
            ]);
            $orgFields = \App\Support\OrganizationAffiliation::enabled();
            // FIX-02-DEC: only a student who answers YES gives organization details; they are
            // validated on the server whatever the form showed. NO clears them.
            $orgClaim = $orgFields && $claimedType === 'student' && ($details['org_representative'] ?? 'no') === 'yes';
            if ($orgClaim) {
                $request->validate(\App\Support\OrganizationAffiliation::rules(), \App\Support\OrganizationAffiliation::messages());
            }
            $memberDetails = [
                'school_id_number' => $claimedType === 'student' ? trim((string) ($details['school_id_number'] ?? '')) ?: null : null,
                'faculty_id' => $claimedType === 'faculty' ? trim((string) ($details['faculty_id'] ?? '')) ?: null : null,
                // A student's only position is the one in their organization (set below).
                'position' => $claimedType === 'student' ? null : (trim((string) ($details['position'] ?? '')) ?: null),
            ];
            if ($orgFields) {
                $adviser = $claimedType === 'faculty' && ($details['faculty_adviser'] ?? 'no') === 'yes';
                $memberDetails += [
                    'staff_id' => $claimedType === 'staff' ? trim((string) ($details['staff_id'] ?? '')) ?: null : null,
                    'claimed_faculty_adviser' => $adviser,
                    'claimed_student_organization_id' => $adviser ? ($details['adviser_organization_id'] ?? null) : null,
                ];
                if ($claimedType === 'student' && ! $orgClaim) {
                    $memberDetails = \App\Support\OrganizationAffiliation::notApplicableColumns() + $memberDetails;
                }
            }
        }

        $fullName = User::formatFullName(
            $data['surname'],
            $data['first_name'],
            $data['middle_name'] ?? null,
        );

        // Normalize organization / purpose: treat common 'Individual' markers and empty strings as null
        $org = $data['office_or_organization'] ?? null;
        if (is_string($org)) {
            $org = trim($org);
            $lower = strtolower($org);
            if ($org === '' || in_array($lower, ['individual','personal','individual / personal','n/a','none'], true)) {
                $org = null;
            }
        }

        // Fetch department to get college-related info if needed
        $department = null;
        if (!empty($data['department_id'])) {
            $department = Department::find($data['department_id']);
            if ($department && !empty($data['college_id']) && (int) $department->college_id !== (int) $data['college_id']) {
                return back()->withErrors(['department_id' => 'Please select a department under the selected college.'])->withInput();
            }
        }

        // Get department name for storage
        $departmentName = $department ? $department->name : null;

        // Private disk only; deleted once the Supply Office reviews them.
        $documents = $verificationEnabled ? AccountVerificationDocuments::storeFor($request, $claimedType) : ['columns' => [], 'files' => []];
        if ($orgClaim) {
            // FIX-07: the officer proof is reviewed separately from identity.
            $orgColumns = \App\Support\OrganizationAffiliation::storeClaim($request);
            if ($orgColumns['org_affiliation_file']) {
                $documents['files'][] = $orgColumns['org_affiliation_file'];
            }
            // The requested position is shown with the request; privileges wait for authorization.
            $memberDetails = $orgColumns + ['position' => $orgColumns['org_affiliation_position']] + $memberDetails;
        }

        // DEC15-001: the earlier, never-verified attempt's documents are replaced by the new ones.
        $replacedFiles = $pendingAccount
            ? array_values(array_filter([$pendingAccount->verification_id_file, $pendingAccount->verification_affiliation_file, $pendingAccount->org_affiliation_file ?? null]))
            : [];

        try {
        $user = DB::transaction(function () use ($data, $fullName, $org, $departmentName, $googleProfile, $isGoogleRegistration, $verificationEnabled, $claimedType, $documents, $privacyConsentEnabled, $memberDetails, $pendingAccount): User {
            $attributes = [
                'username' => strtolower(trim($data['username'])),
                'password' => Hash::make($data['password'] ?? bin2hex(random_bytes(24))),
                'name' => $fullName,
                'role' => 'requestor',
                'requestor_type' => 'outsider',
                'is_active' => true,
                'school_id_number' => $data['school_id_number'] ?? null,
                'office_or_organization' => $org,
                'organization_type' => ($data['organization_type'] ?? null) === 'Other' && filled($data['organization_type_other'] ?? null)
                    ? 'Other: ' . trim($data['organization_type_other'])
                    : ($data['organization_type'] ?? null),
                'contact_number' => \App\Support\PhilippineMobile::normalize($data['contact_number'] ?? null),
                'department' => $departmentName,
                'college_id' => $data['college_id'] ?? null,
                'department_id' => $data['department_id'] ?? null,
                'google_id' => $isGoogleRegistration ? ($googleProfile['google_id'] ?? null) : null,
                'email_verified_at' => $isGoogleRegistration ? now() : null,
            ];

            if ($pendingAccount) {
                // Same account, fresh details: earlier verification and organization claims are cleared first.
                $locked = User::query()->whereKey($pendingAccount->id)->lockForUpdate()->firstOrFail();
                $reset = [];
                foreach (array_keys($locked->getAttributes()) as $column) {
                    if (str_starts_with($column, 'verification_') || str_starts_with($column, 'org_affiliation_') || str_starts_with($column, 'claimed_')
                        || in_array($column, ['faculty_id', 'staff_id', 'school_id_number', 'position'], true)) {
                        $reset[$column] = null;
                    }
                }
                // NOT NULL columns go back to their defaults instead of null.
                if (array_key_exists('verification_status', $locked->getAttributes())) {
                    $reset['verification_status'] = 'verified';
                }
                if (array_key_exists('claimed_faculty_adviser', $locked->getAttributes())) {
                    $reset['claimed_faculty_adviser'] = false;
                }
                $attributes['password'] = Hash::make($data['password'] ?? bin2hex(random_bytes(24)));
                $locked->forceFill($reset + [
                    'otp_hash' => null,
                    'otp_expires_at' => null,
                    'otp_attempts' => 0,
                ])->forceFill($attributes)->save();
                $user = $locked;
            } else {
                $user = User::create($attributes);
            }

            if ($privacyConsentEnabled) {
                $user->forceFill(['privacy_accepted_at' => now()])->save();
            }

            if ($verificationEnabled) {
                // Outsider rules apply until the Supply Office approves the account.
                $user->forceFill($documents['columns'] + $memberDetails + [
                    'position' => null,
                    'requestor_type' => 'outsider',
                    'verified_at' => null,
                ])->save();
            }

            $this->recordUserAudit(null, $user, $pendingAccount ? 'user_registration_resubmitted' : 'user_created', ($pendingAccount ? 'Registration resubmitted before email verification' : 'Self-registered requestor account') . ' (claimed: ' . $claimedType . ').', [], [
                'name' => $user->name,
                'username' => $user->username,
                'role' => $user->role,
                'requestor_type' => $user->requestor_type,
            ]);

            return $user;
        });
        } catch (\Throwable $exception) {
            AccountVerificationDocuments::deleteFiles($documents['files']);
            throw $exception;
        }
        AccountVerificationDocuments::deleteFiles($replacedFiles);

        if ($isGoogleRegistration) {
            $request->session()->forget(['google_registration_profile', 'google_registration_type']);
            // DEC15-005: a new account waits for Account Verification before it can sign in.
            if ($user->isLoginBlockedByVerification()) {
                return redirect()->route('login')->with('status', 'Your account was created. It is now waiting for Account Verification by the Supply Office. We will email you when it is approved; you can sign in then.');
            }
            Auth::login($user);
            return redirect()->route('requestor.index');
        }

        $request->session()->put('registration_user_id', $user->id);
        $this->sendOtp($user, $request);

        return redirect()->route('register.verify');
    }

    public function showVerify(Request $request)
    {
        $user = $this->pendingRegistrationUser($request);
        abort_unless($user, 404);

        return view('auth.verify-otp', [
            'email' => $user->username,
            'expiresAt' => $user->otp_expires_at,
            'expired' => ! $user->otp_hash || $user->otp_expires_at?->isPast(),
            'attemptsLeft' => max(0, self::OTP_MAX_ATTEMPTS - (int) $user->otp_attempts),
            'resendWait' => $this->resendWaitSeconds($user),
            'codeMinutes' => self::OTP_VALID_MINUTES,
        ]);
    }

    public function verify(Request $request)
    {
        $user = $this->pendingRegistrationUser($request);
        abort_unless($user, 404);

        $data = $request->validate(['otp' => ['required', 'digits:6']], [
            'otp.required' => 'Enter the 6-digit code.',
            'otp.digits' => 'The code has 6 digits.',
        ]);
        if ($user->otp_expires_at?->isPast() || !$user->otp_hash) {
            return back()->withErrors(['otp' => 'This code has expired. Request a new code.']);
        }

        if ($user->otp_attempts >= self::OTP_MAX_ATTEMPTS) {
            return back()->withErrors(['otp' => 'Too many incorrect attempts. Request a new code.']);
        }

        if (!Hash::check($data['otp'], $user->otp_hash)) {
            $user->increment('otp_attempts');
            $left = self::OTP_MAX_ATTEMPTS - (int) $user->otp_attempts;
            if ($left <= 0) {
                // DEC15-001: the code stops working after the last allowed attempt.
                $user->forceFill(['otp_hash' => null, 'otp_expires_at' => null])->save();
                return back()->withErrors(['otp' => 'Too many incorrect attempts. Request a new code.']);
            }

            return back()->withErrors(['otp' => 'The verification code is incorrect. ' . $left . ' ' . ($left === 1 ? 'attempt' : 'attempts') . ' left.']);
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'otp_hash' => null,
            'otp_expires_at' => null,
            'otp_attempts' => 0,
        ])->save();

        // Identity and Affiliation Verification: confirming the email address does not verify
        // the account; only the Supply Office review of the documents does.
        $request->session()->forget('registration_user_id');
        $this->recordUserAudit(null, $user, 'email_verified', 'Email address verified with the registration code.', [], ['email_verified_at' => (string) $user->email_verified_at]);
        // DEC15-005: confirming the email does not grant sign-in; the Supply Office must verify the account.
        if ($user->isLoginBlockedByVerification()) {
            return redirect()->route('login')->with('status', 'Your email has been verified. Your account is now waiting for Account Verification by the Supply Office. We will email you when it is approved; you can sign in then.');
        }
        Auth::login($user);
        $request->session()->regenerate();

        $next = \App\Models\User::verificationEnabled() && $user->verification_status === 'pending'
            ? ' Your account is now waiting for Account Verification by the Supply Office.'
            : '';

        return redirect()->route('requestor.index')->with('success', 'Your email has been verified.' . $next);
    }

    private function recordUserAudit(?User $actor, User $targetUser, string $action, string $details, array $oldValues, array $newValues): void
    {
        AuditLog::create([
            'actor_id' => $actor?->id,
            'target_user_id' => $targetUser->id,
            'action' => $action,
            'details' => $details,
            'old_values' => $oldValues,
            'new_values' => $newValues,
        ]);
    }

    public function resendOtp(Request $request)
    {
        $user = $this->pendingRegistrationUser($request);
        abort_unless($user, 404);

        // DEC15-001: one new code per minute, at most 5 per hour.
        if (($wait = $this->resendWaitSeconds($user)) > 0) {
            return back()->withErrors(['otp' => 'Please wait ' . $wait . ' seconds before requesting another code.']);
        }
        $key = 'registration-otp:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['otp' => 'Too many codes were requested. Please try again in ' . max(1, (int) ceil(RateLimiter::availableIn($key) / 60)) . ' minutes.']);
        }
        RateLimiter::hit($key, 3600);
        $this->sendOtp($user, $request);

        return back()->with('status', 'A new verification code was sent. Earlier codes no longer work.');
    }

    public function departments(College $college)
    {
        return response()->json($college->departments()->orderBy('name')->get(['id', 'name']));
    }

    private function pendingRegistrationUser(Request $request): ?User
    {
        return User::whereKey($request->session()->get('registration_user_id'))
            ->whereNull('email_verified_at')
            ->first();
    }

    /** DEC15-001: verification code rules. */
    private const OTP_VALID_MINUTES = 10;

    private const OTP_MAX_ATTEMPTS = 5;

    private const OTP_RESEND_SECONDS = 60;

    private function resendWaitSeconds(User $user): int
    {
        if (! $user->otp_last_sent_at) {
            return 0;
        }

        return max(0, self::OTP_RESEND_SECONDS - (int) $user->otp_last_sent_at->diffInSeconds(now(), true));
    }

    private function sendOtp(User $user, Request $request): void
    {
        // A new code replaces (invalidates) every earlier one; only its hash is stored.
        $otp = (string) random_int(100000, 999999);
        $user->forceFill([
            'otp_hash' => Hash::make($otp),
            'otp_expires_at' => now()->addMinutes(self::OTP_VALID_MINUTES),
            'otp_attempts' => 0,
            'otp_last_sent_at' => now(),
        ])->save();
        Mail::to($user->username)->send(new RegistrationOtp($otp, self::OTP_VALID_MINUTES, $user->name));
    }

    /** FIX-04: GET /logout (e.g. after the host's security check) - sign out through POST + CSRF. */
    public function logoutPage(Request $request)
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        return response()->view('auth.logout-continue')->header('Cache-Control', 'no-store, private');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    private function isGoogleEligibleRequestor(?User $user): bool
    {
        return $user instanceof User
            && $user->role === 'requestor'
            && in_array($user->requestor_type, ['student', 'faculty', 'staff', 'outsider'], true);
    }

    private function redirectByRole(string $role)
    {
        return match (true) {
            in_array($role, ['admin', 'facility_admin'], true) || $role === 'supply_office' => redirect()->route('supply-office.index'),
            $role === 'igp' => redirect()->route('igp.index'),
            str_starts_with($role, 'custodian') => redirect()->route('custodian.index'),
            default => redirect()->route('requestor.index'),
        };
    }
}