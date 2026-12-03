<x-biometric.layout title="Biometric enrolment" subtitle="Enrol a student's fingerprints and irises for the desk identity check.">
    <form method="GET" class="mb-4 flex flex-wrap items-end gap-3">
        <div><label class="label" for="q">Student reference starts with</label><input class="input" id="q" name="q" value="{{ $q }}" maxlength="64"></div>
        <button class="btn-ghost" type="submit">Search</button>
    </form>
    <div class="card overflow-x-auto !p-0">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-soft text-muted"><tr><th class="px-4 py-2">Student reference</th><th class="px-4 py-2">Name</th><th class="px-4 py-2">Enrolment</th><th class="px-4 py-2"></th></tr></thead>
            <tbody class="divide-y divide-slate-soft">
            @forelse($students as $s)
                @php($e = $enrolled->get($s->user_id))
                <tr>
                    <td class="px-4 py-2 font-mono">{{ $s->student_reference }}</td>
                    <td class="px-4 py-2">{{ $names[$s->user_id] ?? '-' }}</td>
                    <td class="px-4 py-2">{{ $e ? 'Enrolled '.$e->enrolled_at?->format('Y-m-d') : 'Not enrolled' }}</td>
                    <td class="px-4 py-2 text-right">@unless($e)<a class="btn-primary !py-1.5" href="{{ route('issuer.biometrics.create', $s->student_reference) }}">Enrol</a>@endunless</td>
                </tr>
            @empty
                <tr><td colspan="4" class="px-4 py-6 text-muted">No students found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $students->links() }}</div>
</x-biometric.layout>
