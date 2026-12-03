<x-layouts.app title="Change password">
    @if(auth()->user()->must_change_password)
        <div role="alert" class="mb-5 max-w-md rounded-md border border-warn bg-warn/15 p-3 text-sm">Your password was set by KUET staff. Choose your own password to continue.</div>
    @endif
    <form method="POST" action="{{ route('account.password.update') }}" class="card max-w-md space-y-4">
        @csrf
        <x-field name="current_password" label="Current password" type="password" autocomplete="current-password" />
        <x-field name="password" :label="'New password (min '.config('academiq.password_min').' characters)'" type="password" autocomplete="new-password" />
        <x-field name="password_confirmation" label="Confirm new password" type="password" autocomplete="new-password" />
        <button class="btn-primary" type="submit">Change password</button>
    </form>
    @if(auth()->user()->hasRole('student'))
        <p class="mt-4 max-w-md text-sm text-muted">This is your sign-in password. The wallet passphrase is separate and is not changed here.</p>
    @endif
</x-layouts.app>
