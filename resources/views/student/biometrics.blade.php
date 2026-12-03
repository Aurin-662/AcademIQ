<x-biometric.layout title="Biometric templates" subtitle="What is stored about your fingerprints and irises. You can delete it at any time.">
    @if($enrolment)
        <div class="card text-sm">
            <dl class="grid gap-3 sm:grid-cols-2">
                <div><dt class="text-muted">Stored templates</dt><dd class="font-medium">@foreach($enrolment->positions as $p){{ ucfirst(str_replace([':', '_'], [' – ', ' '], $p)) }}@unless($loop->last), @endunless @endforeach</dd></div>
                <div><dt class="text-muted">Enrolled</dt><dd class="font-medium">{{ $enrolment->enrolled_at?->format('Y-m-d H:i') }} by {{ $enrolledBy ?? 'an issuer' }}</dd></div>
                <div><dt class="text-muted">Consent recorded</dt><dd class="font-medium">{{ $enrolment->consent_at?->format('Y-m-d H:i') }}</dd></div>
                <div><dt class="text-muted">{{ $enrolment->isExpired() ? 'Expired' : 'Deleted automatically after' }}</dt><dd class="font-medium">{{ $enrolment->expires_at?->format('Y-m-d') }}</dd></div>
                <div><dt class="text-muted">Source</dt><dd class="font-medium">{{ $enrolment->simulated ? 'Simulated (dataset images, not a scanner)' : 'Scanner' }}</dd></div>
            </dl>
            <p class="mt-4 text-muted">The templates are encrypted. No images of your fingers or eyes are stored.</p>
            <form method="POST" action="{{ route('student.biometrics.destroy') }}" class="mt-4" onsubmit="return confirm('Delete your biometric templates? This cannot be undone.')">
                @csrf @method('DELETE')
                <button class="btn-danger" type="submit">Delete my templates</button>
            </form>
        </div>
    @else
        <div class="card text-sm text-muted">No biometric templates are stored for you.</div>
    @endif

    @if($checks->isNotEmpty())
        <h2 class="mb-2 mt-8 text-lg font-bold">Identity checks about you</h2>
        <div class="card overflow-x-auto !p-0">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-soft text-muted"><tr><th class="px-4 py-2">Request</th><th class="px-4 py-2">Asked by</th><th class="px-4 py-2">Requested</th><th class="px-4 py-2">Result</th></tr></thead>
                <tbody class="divide-y divide-slate-soft">
                @foreach($checks as $c)
                    <tr><td class="px-4 py-2 font-mono">{{ $c->check_id }}</td><td class="px-4 py-2">{{ $c->company_name }}</td>
                        <td class="px-4 py-2">{{ $c->created_at?->format('Y-m-d H:i') }}</td><td class="px-4 py-2">{{ $c->forEmployer()['result'] }}{{ $c->status === 'locked' ? ' (waiting for KUET staff review)' : '' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-biometric.layout>
