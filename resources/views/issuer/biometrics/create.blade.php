<x-biometric.layout :title="'Enrol '.$student->name" :subtitle="'Student reference '.$ref.($department ? ' · '.$department : '')">
    @error('enrolment')<div role="alert" class="mb-4 rounded-lg border border-bad/30 bg-bad/10 p-3 text-sm text-bad">{{ $message }}</div>@enderror

    @if($enrolment)
        <div class="card text-sm">
            <p>This student was enrolled on {{ $enrolment->enrolled_at?->format('Y-m-d H:i') }}.</p>
            <p class="mt-2 text-muted">To enrol again, the student must first delete the existing templates.</p>
            <a class="btn-ghost mt-4" href="{{ route('issuer.biometrics.index') }}">Back to students</a>
        </div>
    @else
        @if($simulation)
            <x-biometric.dataset-picker :fp-people="$fpPeople" :iris-people="$irisPeople" :fp-person="$fpPerson" :iris-person="$irisPerson" />
        @endif

        <form method="POST" action="{{ route('issuer.biometrics.store', $ref) }}" enctype="multipart/form-data" class="grid gap-4 sm:grid-cols-2">
            @csrf
            <input type="hidden" name="fp_person" value="{{ $fpPerson }}">
            <input type="hidden" name="iris_person" value="{{ $irisPerson }}">
            @foreach($slots as $name => $spec)
                @php($isFinger = $spec['position'] === null)
                <x-biometric.capture-slot :slot_name="$name" :label="$spec['label']" :position="$spec['position']" :simulation="$simulation"
                    :positions="$isFinger ? \App\Enums\Modality::Fingerprint->positions() : []"
                    :images="$isFinger ? $fpImages : array_values(array_filter($irisImages, fn ($i) => $i['position'] === $spec['position']))" />
            @endforeach
            <div class="card space-y-3 text-sm sm:col-span-2">
                <label class="flex gap-2"><input type="checkbox" name="consent" value="1" required> Student consented to the storage of their biometric templates.</label>
                <p class="text-muted">Only encrypted templates are stored, for up to {{ config('academiq.biometric.retention_days') }} days. Images are not kept.</p>
                <button class="btn-primary" type="submit">Enrol student</button>
            </div>
        </form>
    @endif
</x-biometric.layout>
