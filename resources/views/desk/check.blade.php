<x-biometric.layout :title="'Identity check '.$check->check_id" :subtitle="($studentName ?? 'Unknown student').' · '.$check->student_reference.' · requested by '.$check->company_name">
    @if($result = session('identity_result'))
        @php($style = ['MATCH' => 'border-ok bg-ok/10 text-ok', 'NO MATCH' => 'border-bad bg-bad/10 text-bad', 'RETRY' => 'border-warn bg-warn/15 text-ink'][$result['outcome']] ?? 'border-slate-300 bg-slate-soft text-ink')
        <div role="alert" class="mb-4 rounded-lg border-2 p-4 {{ $style }}">
            <p class="font-display text-2xl font-extrabold">{{ $result['outcome'] }}</p>
            <p class="mt-1 text-sm">{{ $result['message'] }}</p>
        </div>
    @endif

    @if($blocker)
        <div class="card text-sm">
            <p>{{ $blocker }}</p>
            <a class="btn-ghost mt-4" href="{{ route('desk.dashboard') }}">Back to requests</a>
        </div>
    @else
        <p class="mb-4 text-sm text-muted">Both the fingerprint and the iris must match. Attempts left: <strong>{{ $check->attemptsLeft() }}</strong>. Poor-quality captures do not use an attempt.</p>
        @if($simulation)
            <x-biometric.dataset-picker :fp-people="$fpPeople" :iris-people="$irisPeople" :fp-person="$fpPerson" :iris-person="$irisPerson" />
        @endif
        <form method="POST" action="{{ route('desk.attempt', $check->check_id) }}" enctype="multipart/form-data" class="grid gap-4 sm:grid-cols-2">
            @csrf
            <input type="hidden" name="fp_person" value="{{ $fpPerson }}">
            <input type="hidden" name="iris_person" value="{{ $irisPerson }}">
            @foreach($slots as $name => $spec)
                <x-biometric.capture-slot :slot_name="$name" :label="$spec['label']" :positions="$spec['positions']" :images="$spec['images']" :simulation="$simulation" />
            @endforeach
            <div class="sm:col-span-2"><button class="btn-primary" type="submit">Check identity</button></div>
        </form>
    @endif
</x-biometric.layout>
