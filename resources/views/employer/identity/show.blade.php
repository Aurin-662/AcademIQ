<x-biometric.layout :title="'Identity check '.$row['check_id']">
    <div class="card max-w-2xl text-sm">
        <p class="font-display text-2xl font-extrabold {{ $row['confirmed'] === true ? 'text-ok' : ($row['confirmed'] === false ? 'text-bad' : 'text-ink') }}">{{ $row['result'] }}</p>
        <dl class="mt-4 grid gap-3 sm:grid-cols-2">
            <div><dt class="text-muted">Token</dt><dd class="font-mono font-medium">{{ $row['token_id'] }}</dd></div>
            <div><dt class="text-muted">Method</dt><dd class="font-medium">{{ $row['method'] }}</dd></div>
            <div><dt class="text-muted">Requested</dt><dd class="font-medium">{{ $row['requested_at']?->format('Y-m-d H:i') }}</dd></div>
            <div><dt class="text-muted">Decided</dt><dd class="font-medium">{{ $row['time']?->format('Y-m-d H:i') ?? '-' }}</dd></div>
            <div><dt class="text-muted">Simulated</dt><dd class="font-medium">{{ $row['simulated'] === null ? '-' : ($row['simulated'] ? 'Yes: dataset images, not a scanner' : 'No') }}</dd></div>
        </dl>
        @if($row['simulated'])<p class="mt-4 rounded-md border border-warn bg-warn/15 p-3 font-semibold">A simulated result proves nothing about a real person.</p>@endif
        <a class="btn-ghost mt-4" href="{{ route('employer.identity.index') }}">All identity checks</a>
    </div>
</x-biometric.layout>
