<x-biometric.layout title="Identity reviews" subtitle="Requests locked after failed attempts. Staff can reopen or close them, but cannot confirm identity.">
    @error('review')<div role="alert" class="mb-4 rounded-lg border border-bad/30 bg-bad/10 p-3 text-sm text-bad">{{ $message }}</div>@enderror
    @forelse($locked as $c)
        <div class="card mb-4 text-sm">
            <p class="font-mono font-bold">{{ $c->check_id }}</p>
            <p>{{ $names[$c->student_id] ?? '-' }} <span class="font-mono text-muted">{{ $c->student_reference }}</span> · requested by {{ $c->company_name }} · locked {{ $c->decided_at?->format('Y-m-d H:i') }}</p>
            <ul class="mt-2 list-disc pl-5 text-muted">
                @foreach($c->history ?? [] as $h)
                    <li>{{ \Illuminate\Support\Carbon::parse($h['at'])->format('Y-m-d H:i') }}: {{ $h['outcome'] }} ({{ $names[$h['operator_id']] ?? 'operator' }})</li>
                @endforeach
            </ul>
            <form method="POST" action="{{ route('admin.identity.review', $c->check_id) }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <div class="min-w-64 flex-1"><label class="label" for="note_{{ $c->check_id }}">Review note (internal)</label>
                    <input class="input" id="note_{{ $c->check_id }}" name="note" maxlength="500" required></div>
                <button class="btn-ghost" name="action" value="unlock" type="submit">Reopen for new attempts</button>
                <button class="btn-danger" name="action" value="close" type="submit">Close as not confirmed</button>
            </form>
        </div>
    @empty
        <div class="card text-sm text-muted">Nothing is waiting for review.</div>
    @endforelse
</x-biometric.layout>
