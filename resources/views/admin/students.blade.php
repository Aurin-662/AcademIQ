<x-layouts.app title="Students" subtitle="Create student accounts and see who has set up a wallet.">
    <form method="POST" action="{{ route('admin.students.store') }}" class="card mb-8 grid gap-4 sm:grid-cols-2"
          x-data="studentForm({ name: @js(old('name', '')), roll: @js(old('student_reference', '')), email: @js(old('email', '')), domain: @js(config('academiq.student_email_domain')) })">
        @csrf
        <h2 class="text-lg font-bold sm:col-span-2">New student account</h2>
        <x-field name="name" label="Full name" x-model="name" />
        <x-field name="student_reference" label="Roll (7 digits)" inputmode="numeric" x-model="roll" />
        <x-department-select required />
        <div>
            <x-field name="email" label="Email" type="email" x-model="email" />
            <p class="mt-1 text-xs text-muted" x-show="suggested" x-cloak>KUET address: <button type="button" class="font-mono underline" @click="email = suggested" x-text="suggested"></button></p>
        </div>
        <x-field name="password" :label="'Initial password (min '.config('academiq.password_min').')'" type="password" autocomplete="new-password" />
        <p class="self-end text-xs text-muted">The student must replace this password at the first sign-in.</p>
        <div class="sm:col-span-2"><button class="btn-primary" type="submit">Create student account</button></div>
    </form>

    @if($orphans->isNotEmpty())
        <div class="card mb-8 border-warn">
            <h2 class="text-lg font-bold">Accounts without a roll</h2>
            <p class="mb-3 text-sm text-muted">These student accounts cannot use a wallet or receive a credential until a roll and department are added.</p>
            @foreach($orphans as $u)
                <form method="POST" action="{{ route('admin.students.attach', $u) }}" class="mb-3 flex flex-wrap items-end gap-3 border-t border-slate-soft pt-3">
                    @csrf
                    <p class="min-w-48 flex-1 text-sm"><span class="font-semibold">{{ $u->name }}</span><br><span class="text-muted">{{ $u->email }}</span></p>
                    <div><label class="label" for="roll_{{ $u->getKey() }}">Roll</label><input class="input" id="roll_{{ $u->getKey() }}" name="student_reference" required inputmode="numeric"></div>
                    <div><label class="label" for="dept_{{ $u->getKey() }}">Department</label><select class="input" id="dept_{{ $u->getKey() }}" name="department" required><option value="">Choose…</option>@foreach(\App\Services\Accounts\StudentAccounts::departments() as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach</select></div>
                    <button class="btn-ghost">Add roll</button>
                </form>
            @endforeach
        </div>
    @endif

    <form method="GET" class="mb-3 flex flex-wrap items-end gap-3">
        <div><label class="label" for="q">Search by roll</label><input class="input" id="q" name="q" value="{{ $q }}"></div>
        <button class="btn-ghost" type="submit">Search</button>
    </form>
    <div class="card overflow-x-auto !p-0">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-soft text-muted"><tr><th class="px-4 py-2">Roll</th><th class="px-4 py-2">Student</th><th class="px-4 py-2">Department</th><th class="px-4 py-2">Account</th><th class="px-4 py-2">Wallet</th></tr></thead>
            <tbody class="divide-y divide-slate-soft">
            @forelse($students as $s)
                <tr><td class="px-4 py-2 font-mono">{{ $s->student_reference }}</td>
                    <td class="px-4 py-2">{{ $users[$s->user_id]->name ?? '-' }}<br><span class="text-xs text-muted">{{ $users[$s->user_id]->email ?? '' }}</span></td>
                    <td class="px-4 py-2">{{ $departments[$s->student_reference] ?? '-' }}</td>
                    <td class="px-4 py-2"><x-status :value="$s->account_status" />
                        @if($s->isUnconfirmed())
                            <span class="badge mt-1 bg-warn/20 text-ink">Self-registered, not confirmed</span>
                            <form method="POST" action="{{ route('admin.students.confirm', $s->student_reference) }}" class="mt-1" onsubmit="return confirm('Have you checked that this account belongs to this student?')">@csrf<button class="btn-ghost !py-1">Confirm</button></form>
                        @endif</td>
                    <td class="px-4 py-2">{{ $s->wallet_public_key ? 'Ready' : 'Not set up' }}</td></tr>
            @empty
                <tr><td colspan="5" class="px-4 py-6 text-muted">No students found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $students->links() }}</div>
</x-layouts.app>
