<x-layouts.app title="Users">
    <form method="POST" action="{{ route('admin.users.store') }}" class="card mb-8 grid gap-4 sm:grid-cols-2" x-data="{ role: @js(old('role', 'admin')) }">
        @csrf
        <h2 class="text-lg font-bold sm:col-span-2">Provision account</h2>
        <x-field name="name" label="Name" />
        <x-field name="email" label="Email" type="email" />
        <div>
            <label class="label" for="role">Role</label>
            <select class="input" id="role" name="role" required x-model="role">@foreach($roles as $r)<option value="{{ $r->value }}" @selected(old('role') === $r->value)>{{ $r->label() }}</option>@endforeach</select>
        </div>
        <x-field name="password" :label="'Initial password (min '.config('academiq.password_min').')'" type="password" autocomplete="new-password" />
        <template x-if="role === 'student'">
            <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2">
                <x-field name="student_reference" label="Roll (7 digits)" inputmode="numeric" />
                <x-department-select required />
            </div>
        </template>
        <p class="text-xs text-muted sm:col-span-2">The user must replace the initial password at the first sign-in.</p>
        <div class="sm:col-span-2"><button class="btn-primary" type="submit">Create account</button></div>
    </form>
    @if($errors->reset->any())<div role="alert" class="mb-4 rounded-md border border-bad/30 bg-bad/10 p-3 text-sm text-bad">Password not reset: {{ $errors->reset->first() }}</div>@endif
    <div class="card overflow-x-auto !p-0">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-soft text-muted"><tr><th class="px-4 py-2">Name</th><th class="px-4 py-2">Email</th><th class="px-4 py-2">Role</th><th class="px-4 py-2">Status</th><th class="px-4 py-2"></th></tr></thead>
            <tbody class="divide-y divide-slate-soft">
            @foreach($users as $u)
                <tr><td class="px-4 py-2">{{ $u->name }}</td><td class="px-4 py-2">{{ $u->email }}</td><td class="px-4 py-2">{{ $u->roleEnum()->label() }}</td>
                    <td class="px-4 py-2"><span class="badge {{ $u->is_active ? 'bg-ok/10 text-ok' : 'bg-bad/10 text-bad' }}">{{ $u->is_active ? 'Active' : 'Inactive' }}</span></td>
                    <td class="px-4 py-2">@unless($u->is(auth()->user()))
                        <div class="flex flex-wrap items-center justify-end gap-2">
                            <form method="POST" action="{{ route('admin.users.password', $u) }}" class="flex items-center gap-2" onsubmit="return confirm('Set this temporary password?')">@csrf
                                <input class="input !w-36 !py-1" type="password" name="password" required minlength="{{ config('academiq.password_min') }}" maxlength="200" placeholder="New password" aria-label="Temporary password for {{ $u->email }}" autocomplete="new-password">
                                <button class="btn-ghost !py-1">Reset password</button></form>
                            <form method="POST" action="{{ route('admin.users.toggle', $u) }}" onsubmit="return confirm('{{ $u->is_active ? 'Deactivate' : 'Activate' }} this account?')">@csrf<button class="btn-ghost !py-1">{{ $u->is_active ? 'Deactivate' : 'Activate' }}</button></form>
                        </div>
                    @endunless</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $users->links() }}</div>
</x-layouts.app>
