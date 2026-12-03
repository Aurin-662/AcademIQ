@props(['slot_name', 'label', 'position' => null, 'positions' => [], 'images' => [], 'simulation' => true, 'selected' => null, 'uploads' => true])
<fieldset class="card space-y-3">
    <legend class="font-display font-bold">{{ $label }}</legend>
    @if($simulation)
        <div><label class="label" for="{{ $slot_name }}_sample">Dataset image</label>
            <select class="input" id="{{ $slot_name }}_sample" name="slots[{{ $slot_name }}][sample]">
                <option value="">Choose…</option>
                @foreach($images as $i)
                    @php($value = $i['position'].'|'.$i['sample'])
                    <option value="{{ $value }}" @selected(old("slots.$slot_name.sample", $selected) === $value)>{{ str_replace('_', ' ', $i['position']) }} · {{ $i['sample'] }}{{ $i['poor'] ? ' (poor quality)' : '' }}</option>
                @endforeach
            </select></div>
        @if($uploads)
        <div><label class="label" for="{{ $slot_name }}_upload">…or upload an image (up to {{ ini_get('upload_max_filesize') }}B)</label>
            <input class="input" id="{{ $slot_name }}_upload" type="file" name="slots[{{ $slot_name }}][upload]" accept="image/png,image/jpeg,image/bmp,image/tiff"></div>
        @endif
    @endif
    @if($position === null && ($uploads || ! $simulation))
        @php($noun = $positions && ! array_diff($positions, \App\Enums\Modality::Iris->positions()) ? 'Eye' : 'Finger')
        <div><label class="label" for="{{ $slot_name }}_position">{{ $noun }}{{ $simulation ? ' (needed for an upload)' : '' }}</label>
            <select class="input" id="{{ $slot_name }}_position" name="slots[{{ $slot_name }}][position]">
                <option value="">Choose…</option>
                @foreach($positions as $p)<option value="{{ $p }}" @selected(old("slots.$slot_name.position") === $p)>{{ str_replace('_', ' ', $p) }}</option>@endforeach
            </select></div>
    @endif
    @error("slots.$slot_name")<p class="text-sm font-semibold text-bad">{{ $message }}</p>@enderror
    @error("slots.$slot_name.upload")<p class="text-sm font-semibold text-bad">{{ $message }}</p>@enderror
</fieldset>
