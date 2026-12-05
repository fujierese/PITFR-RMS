@extends('layouts.app')

@section('title', 'Organization Authorizations')

@section('content')
@php
    use App\Support\OrganizationAffiliation as Org;
    $field = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm';
@endphp
<div class="mx-auto max-w-6xl space-y-6">
    <header class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm">
        <h1 class="text-2xl font-bold text-slate-900">Organization Authorizations</h1>
        <p class="mt-1 text-sm text-slate-600">Decide which students may submit reservations on behalf of a student organization. This is separate from account verification (identity and PIT affiliation), which the Supply Office handles. A student needs both a verified account and an authorization that is current.</p>
    </header>

    @foreach (['success' => 'border-emerald-200 bg-emerald-50 text-emerald-800', 'info' => 'border-sky-200 bg-sky-50 text-sky-800'] as $key => $tone)
        @if (session($key))
            <div class="rounded-2xl border px-4 py-3 text-sm {{ $tone }}" role="status">{{ session($key) }}</div>
        @endif
    @endforeach
    @if ($errors->any())
        <div class="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">{{ $errors->first() }}</div>
    @endif

    <section class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm" data-org-pending>
        <h2 class="text-lg font-semibold text-slate-900">Waiting for a decision ({{ $pending->count() }})</h2>
        @forelse ($pending as $account)
            @php $selfRequest = (int) $account->id === (int) auth()->id(); @endphp
            <article class="mt-4 grid gap-4 rounded-2xl border border-slate-200 p-4 lg:grid-cols-[1fr_340px]" data-org-request="{{ $account->id }}">
                <dl class="grid grid-cols-[170px_1fr] gap-x-3 gap-y-1 text-sm">
                    <dt class="text-slate-500">Student</dt><dd class="font-semibold text-slate-900">{{ $account->name }}</dd>
                    <dt class="text-slate-500">Account Verification</dt><dd>{{ $account->verificationStatusLabel() }}</dd>
                    <dt class="text-slate-500">Organization</dt><dd class="font-medium">{{ Org::organizationName($account) ?? '—' }}</dd>
                    <dt class="text-slate-500">Position</dt><dd>{{ $account->org_affiliation_position ?? $account->position ?? '—' }}</dd>
                    <dt class="text-slate-500">Evidence</dt>
                    <dd>
                        @if ($account->org_affiliation_file)
                            {{ Org::DOCUMENT_TYPES[$account->org_affiliation_document_type] ?? 'Document' }}{{ $account->org_affiliation_academic_year ? ' · AY ' . $account->org_affiliation_academic_year : '' }}
                            · <a href="{{ route('organization-authorizations.document', $account) }}" target="_blank" rel="noopener" class="font-semibold text-blue-700 hover:underline">Open</a>
                        @else
                            None submitted
                        @endif
                    </dd>
                    <dt class="text-slate-500">Requested</dt><dd>{{ $account->updated_at?->timezone(config('app.timezone'))->format('M j, Y, g:i A') }}</dd>
                </dl>
                @if ($selfRequest)
                    <p class="rounded-xl bg-slate-50 p-3 text-sm text-slate-600">This is your own request. Another authority must decide it.</p>
                @else
                    <div class="space-y-3">
                        <form method="POST" action="{{ route('organization-authorizations.decide', $account) }}" class="space-y-2 rounded-xl border border-emerald-200 p-3">
                            @csrf
                            <input type="hidden" name="decision" value="authorize">
                            <label class="block text-xs font-medium text-slate-700">Valid until
                                <input type="date" name="valid_until" required min="{{ now()->toDateString() }}" value="{{ Org::defaultValidUntil($account->org_affiliation_academic_year)->toDateString() }}" class="{{ $field }} mt-1">
                            </label>
                            <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Authorize</button>
                        </form>
                        <form method="POST" action="{{ route('organization-authorizations.decide', $account) }}" class="space-y-2 rounded-xl border border-rose-200 p-3">
                            @csrf
                            <input type="hidden" name="decision" value="deny">
                            <input name="reason" required maxlength="500" placeholder="Reason (shown to the student)" class="{{ $field }}">
                            <button type="submit" class="w-full rounded-xl border border-rose-300 px-4 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50">Do Not Authorize</button>
                        </form>
                    </div>
                @endif
            </article>
        @empty
            <p class="mt-3 text-sm text-slate-500">No organization authorization requests are waiting.</p>
        @endforelse
    </section>

    <section class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm" data-org-authorized>
        <h2 class="text-lg font-semibold text-slate-900">Representatives</h2>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                    <tr><th class="px-3 py-2">Organization</th><th class="px-3 py-2">Student</th><th class="px-3 py-2">Position</th><th class="px-3 py-2">Valid until</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Revoke</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($memberships as $membership)
                        @php $membershipStatus = Org::membershipStatus($membership); @endphp
                        <tr>
                            <td class="px-3 py-2 font-medium">{{ $membership->organization?->name ?? '—' }}</td>
                            <td class="px-3 py-2">{{ $membership->user?->name }}</td>
                            <td class="px-3 py-2">{{ $membership->membership_role }}</td>
                            <td class="px-3 py-2">{{ $membership->authorized_until?->format('M j, Y') ?? 'No end date' }}</td>
                            <td class="px-3 py-2"><span class="rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ Org::STATUS_TONES[$membershipStatus] }}">{{ Org::statusLabel($membershipStatus) }}</span></td>
                            <td class="px-3 py-2">
                                @if ((int) $membership->user_id !== (int) auth()->id())
                                    <form method="POST" action="{{ route('organization-authorizations.revoke', $membership) }}" class="flex gap-2" data-swal-confirm data-swal-title="Revoke this authorization?" data-swal-text="The student can no longer submit reservations for this organization.">
                                        @csrf
                                        <input name="reason" required minlength="3" maxlength="500" placeholder="Reason" class="{{ $field }} min-w-[140px]">
                                        <button type="submit" class="rounded-xl border border-rose-300 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50">Revoke</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-3 py-4 text-slate-500">No authorized representatives.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($history->isNotEmpty())
        <section class="rounded-[28px] border border-slate-200 bg-white p-6 shadow-sm">
            <h2 class="text-lg font-semibold text-slate-900">Recent activity</h2>
            <ul class="mt-3 divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="py-2"><span class="text-slate-500">{{ $entry->created_at?->timezone(config('app.timezone'))->format('M j, Y, g:i A') }}</span> · <span class="font-semibold">{{ $entry->actor?->name ?? 'System' }}</span>: {{ $entry->details }}</li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
@endsection
