<x-biometric.layout title="Identity checks" subtitle="Desk checks you requested. Open a token to request a new one.">
    <div class="card overflow-x-auto !p-0">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-soft text-muted"><tr><th class="px-4 py-2">Request</th><th class="px-4 py-2">Token</th><th class="px-4 py-2">Result</th><th class="px-4 py-2">Time</th><th class="px-4 py-2">Source</th></tr></thead>
            <tbody class="divide-y divide-slate-soft">
            @forelse($rows as $r)
                <tr><td class="px-4 py-2 font-mono"><a class="underline" href="{{ route('employer.identity.show', $r['check_id']) }}">{{ $r['check_id'] }}</a></td>
                    <td class="px-4 py-2 font-mono">{{ $r['token_id'] }}</td><td class="px-4 py-2 font-medium">{{ $r['result'] }}</td>
                    <td class="px-4 py-2">{{ $r['time']?->format('Y-m-d H:i') ?? '-' }}</td>
                    <td class="px-4 py-2">{{ $r['simulated'] === null ? '-' : ($r['simulated'] ? 'Simulated' : 'Scanner') }}</td></tr>
            @empty
                <tr><td colspan="5" class="px-4 py-6 text-muted">No identity checks yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $links }}</div>
</x-biometric.layout>
