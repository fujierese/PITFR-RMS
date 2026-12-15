<x-mail::message>
{{-- DEC15-001 §2: same PITFR layout as every other system email; only the content differs. --}}
# Verify your email address

Hello {{ $recipientName ?: 'there' }}!

Use this code to verify the email address for your new PITFR account:

<x-mail::panel>
<span style="display:block; text-align:center; font-size:28px; font-weight:700; letter-spacing:8px; color:#065f46;">{{ $otp }}</span>
</x-mail::panel>

The code expires in **{{ $minutes }} minutes** and can be used only once. Requesting a new code makes this one stop working.

**Keep it private.** Never share this code with anyone. PITFR and Supply Office staff will never ask for it.

If you did not create a PITFR account, you can ignore this email; the account will not be activated.

After your email address is verified, PIT student, faculty and staff accounts are reviewed by the Supply Office (Account Verification).
</x-mail::message>
