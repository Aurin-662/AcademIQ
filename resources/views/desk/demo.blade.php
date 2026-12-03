<x-biometric.layout title="Identity match demo" subtitle="Is the person at the company the original owner of the credential?">
@if(! $available)
    <div class="card text-sm">
        <p class="font-semibold">This demo works only in simulation mode.</p>
        <p class="mt-1 text-muted">The capture mode is set to something else, so no controls are shown and no comparison can be run here.</p>
    </div>
@else
    <div class="mb-6 rounded-lg border border-slate-300 bg-slate-soft p-4 text-sm">
        <p>Images come from a demonstration dataset. Several demo images are mirrored or rotated copies, so a result here shows that the system works and <strong>says nothing about real accuracy</strong>.</p>
        <p class="mt-1">The biometric match is <strong>not</strong> a zero-knowledge proof. Zero-knowledge proofs cover the academic claims only.</p>
        <p class="mt-1 text-muted">Demo runs are recorded in the audit log. They use no attempt and change no real identity check.</p>
    </div>

    <div class="card mb-6">
        <h2 class="mb-3 text-lg font-bold">Quick scenarios</h2>
        <div class="flex flex-wrap gap-2">
            @foreach(\App\Http\Controllers\Desk\IdentityDemoController::SCENARIOS as $key => $s)
                <a class="{{ $scenario === $key ? 'btn-primary' : 'btn-ghost' }}" href="{{ route('identity-demo.index', ['scenario' => $key]) }}">{{ $s['label'] }}</a>
            @endforeach
        </div>
        <p class="mt-2 text-xs text-muted">A button fills in the pickers below. Then press Run comparison.</p>
        @if($problem)<p class="mt-2 text-sm font-semibold text-bad">{{ $problem }}</p>@endif
    </div>

    @if($result)
        @php($styles = ['MATCH' => 'border-ok bg-ok/10 text-ok', 'NO MATCH' => 'border-bad bg-bad/10 text-bad', 'RETRY' => 'border-warn bg-warn/15 text-ink', 'NOT CHECKED' => 'border-slate-300 bg-slate-soft text-ink'])
        <div id="result" role="alert" class="mb-6 rounded-xl border-2 p-5 {{ $styles[$result['overall']->value] }}">
            <p class="text-xs font-semibold uppercase tracking-widest">Overall</p>
            <p class="font-display text-4xl font-extrabold">{{ $result['overall']->value }}</p>
            <p class="mt-1 text-lg font-bold">{{ $result['sentence'] }}</p>
            @if($result['detail'])<p class="mt-1 text-sm">{{ $result['detail'] }}</p>@endif
            @if($result['modalities'])
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    @foreach(['fingerprint' => ['Fingerprint', 'score', 1, 'passes at or above'], 'iris' => ['Iris', 'distance', 3, 'passes at or below']] as $m => [$title, $word, $places, $rule])
                        @php($r = $result['modalities'][$m])
                        <div class="rounded-lg border-2 bg-white p-4 {{ $styles[$r['outcome']->value] }}">
                            <p class="text-sm font-semibold text-ink">{{ $title }}</p>
                            <p class="font-display text-2xl font-extrabold">{{ $r['outcome']->value }}</p>
                            <p class="mt-1 font-mono text-sm text-ink">
                                @if($r['value'] === null)
                                    image too poor to compare
                                @else
                                    {{ $word }} {{ number_format($r['value'], $places) }} / threshold {{ $r['threshold'] }}
                                @endif
                            </p>
                            <p class="text-xs text-muted">{{ ucfirst($word) }} {{ $rule }} the threshold.</p>
                        </div>
                    @endforeach
                </div>
                <p class="mt-3 text-xs text-ink">Both must match. The thresholds are provisional and have not been calibrated.</p>
            @endif
            @if($expectation)
                <p class="mt-4 rounded-md border bg-white p-3 text-sm font-semibold {{ $expectation['met'] ? 'border-ok text-ok' : 'border-bad text-bad' }}">
                    Scenario "{{ $expectation['label'] }}": expected {{ $expectation['expected']->value }}, got {{ $result['overall']->value }}.
                    {{ $expectation['met'] ? 'The system behaved as expected.' : 'This is NOT the expected result.' }}
                </p>
            @endif
        </div>
    @endif

    @if($students->isEmpty())
        <div class="card text-sm">
            <p class="font-semibold">No enrolled student yet.</p>
            <p class="mt-1 text-muted">An authorized issuer must first enrol a student under Biometric enrolment. For the quick scenarios, use the <span class="font-mono">demo-001</span> "01" images.</p>
        </div>
    @else
        <x-biometric.dataset-picker :action="route('identity-demo.index')" :fp-people="$fpPeople" :iris-people="$irisPeople" :fp-person="$panels['finger']['person']" :iris-person="$panels['eye']['person']">
            <div class="w-full"><label class="label" for="student">Enrolled student</label>
                <select class="input" id="student" name="student" onchange="this.form.submit()">
                    @foreach($students as $s)<option value="{{ $s['reference'] }}" @selected($enrolment->student_reference === $s['reference'])>{{ $s['name'] }} · {{ $s['reference'] }}</option>@endforeach
                </select></div>
        </x-biometric.dataset-picker>

        @php($thumb = fn (string $m, string $person, string $position, string $sample) => route('identity-demo.image', ['modality' => $m, 'person' => $person, 'position' => $position, 'sample' => $sample]))
        <form method="POST" action="{{ route('identity-demo.run') }}"
              x-data="{ finger: @js($panels['finger']['selected']), eye: @js($panels['eye']['selected']) }"
              @change="if ($event.target.name === 'slots[finger][sample]') finger = $event.target.value; if ($event.target.name === 'slots[eye][sample]') eye = $event.target.value">
            @csrf
            <input type="hidden" name="student" value="{{ $enrolment->student_reference }}">
            <input type="hidden" name="fp_person" value="{{ $panels['finger']['person'] }}">
            <input type="hidden" name="iris_person" value="{{ $panels['eye']['person'] }}">
            @if($scenario)<input type="hidden" name="scenario" value="{{ $scenario }}">@endif

            <div class="grid gap-6 lg:grid-cols-2">
                <section class="min-w-0 space-y-4" aria-labelledby="enrolled-title">
                    <h2 id="enrolled-title" class="text-xl font-bold">Enrolled at KUET</h2>
                    <p class="text-sm text-muted">{{ $students->firstWhere('reference', $enrolment->student_reference)['name'] }} · <span class="font-mono">{{ $enrolment->student_reference }}</span></p>
                    @foreach($panels as $name => $p)
                        <div class="card">
                            <p class="mb-3 font-display font-bold">{{ $p['label'] }}</p>
                            <div class="grid grid-cols-2 gap-3">
                                @foreach($p['enrolled'] as $i)
                                    <figure class="min-w-0">
                                        @if($i['person'])
                                            <img class="h-36 w-full rounded-md border border-slate-soft bg-slate-soft object-contain" src="{{ $thumb($p['modality']->value, $i['person'], $i['position'], $i['sample']) }}" alt="Enrolment image, {{ str_replace('_', ' ', $i['position']) }}">
                                        @else
                                            <div class="flex h-36 items-center justify-center rounded-md border border-dashed border-slate-300 p-2 text-center text-xs text-muted">No dataset image recorded for this enrolment</div>
                                        @endif
                                        <figcaption class="mt-1 break-words text-xs text-muted">{{ str_replace('_', ' ', $i['position']) }}{{ $i['person'] ? ' · '.$i['person'].' '.$i['sample'] : '' }}</figcaption>
                                    </figure>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    <p class="text-xs text-muted">The pictures are the dataset files used at enrolment. The stored templates are never shown.</p>
                </section>

                <section class="min-w-0 space-y-4" aria-labelledby="presented-title">
                    <h2 id="presented-title" class="text-xl font-bold">Presented at the company</h2>
                    <p class="text-sm text-muted">Pick the exact dataset image the person presents.</p>
                    @foreach($panels as $name => $p)
                        <div class="space-y-3">
                            <x-biometric.capture-slot :slot_name="$name" :label="$p['label']" :positions="$p['positions']" :images="$p['images']" :selected="$p['selected']" :uploads="false" />
                            <figure class="card">
                                <template x-if="{{ $name }}">
                                    <img class="h-36 w-full rounded-md border border-slate-soft bg-slate-soft object-contain" alt="Presented {{ strtolower($p['label']) }} image"
                                         :src="@js(url('identity-demo/image/'.$p['modality']->value.'/'.$p['person'])) + '/' + {{ $name }}.replace('|', '/')">
                                </template>
                                <div x-show="! {{ $name }}" class="flex h-36 items-center justify-center rounded-md border border-dashed border-slate-300 text-xs text-muted">{{ $p['person'] ? 'Choose an image' : 'Choose a dataset person above and load images' }}</div>
                                <figcaption class="mt-1 text-xs text-muted">Presented image</figcaption>
                            </figure>
                        </div>
                    @endforeach
                </section>
            </div>

            @if($errors->any())
                <div role="alert" class="mt-4 rounded-md border border-bad/30 bg-bad/10 p-3 text-sm text-bad">{{ $errors->first() }}</div>
            @endif
            <div class="mt-6"><button class="btn-primary w-full !py-3 text-base sm:w-auto" type="submit">Run comparison</button></div>
        </form>
    @endif
@endif
</x-biometric.layout>
