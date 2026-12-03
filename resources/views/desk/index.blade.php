<x-biometric.layout title="Identity desk" subtitle="Requests waiting for a fingerprint and iris check.">
    <p class="mb-4"><a class="btn-ghost" href="{{ route('identity-demo.index') }}">Open the identity match demo</a></p>
    <div class="card overflow-x-auto !p-0">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-soft text-muted"><tr><th class="px-4 py-2">Request</th><th class="px-4 py-2">Student</th><th class="px-4 py-2">Requested by</th><th class="px-4 py-2">Requested</th><th class="px-4 py-2">Attempts left</th></tr></thead>
            <tbody class="divide-y divide-slate-soft">
            @forelse($checks as $c)
                <tr><td class="px-4 py-2 font-mono"><a class="underline" href="{{ route('desk.check', $c->check_id) }}">{{ $c->check_id }}</a></td>
                    <td class="px-4 py-2">{{ $names[$c->student_id] ?? '-' }} <span class="font-mono text-muted">{{ $c->student_reference }}</span></td>
                    <td class="px-4 py-2">{{ $c->company_name }}</td><td class="px-4 py-2">{{ $c->created_at?->format('Y-m-d H:i') }}</td>
                    <td class="px-4 py-2">{{ $c->attemptsLeft() }}</td></tr>
            @empty
                <tr><td colspan="5" class="px-4 py-6 text-muted">No requests are waiting.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $checks->links() }}</div>
</x-biometric.layout>
