@props(['fpPeople', 'irisPeople', 'fpPerson', 'irisPerson', 'action' => null])
<form method="GET" @if($action) action="{{ $action }}" @endif class="card mb-4 flex flex-wrap items-end gap-3">
    {{ $slot }}
    <div><label class="label" for="fp_person">Dataset person (fingerprints)</label>
        <select class="input" id="fp_person" name="fp_person"><option value="">Choose…</option>@foreach($fpPeople as $p)<option value="{{ $p }}" @selected($fpPerson === $p)>{{ $p }}</option>@endforeach</select></div>
    <div><label class="label" for="iris_person">Dataset person (irises)</label>
        <select class="input" id="iris_person" name="iris_person"><option value="">Choose…</option>@foreach($irisPeople as $p)<option value="{{ $p }}" @selected($irisPerson === $p)>{{ $p }}</option>@endforeach</select></div>
    <button class="btn-ghost" type="submit">Load images</button>
    @if(! $fpPeople && ! $irisPeople)<p class="w-full text-sm text-muted">No dataset images found. See storage/simulation/README.md, or upload images below.</p>@endif
</form>
