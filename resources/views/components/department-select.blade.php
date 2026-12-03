@props(['name' => 'department', 'label' => 'Department'])
<div>
    <label class="label" for="{{ $name }}">{{ $label }}</label>
    <select class="input" id="{{ $name }}" name="{{ $name }}" {{ $attributes }}>
        <option value="">Choose…</option>
        @foreach(\App\Services\Accounts\StudentAccounts::departments() as $code => $text)<option value="{{ $code }}" @selected((string) old($name) === (string) $code)>{{ $text }}</option>@endforeach
    </select>
    @error($name)<p class="mt-1 text-sm text-bad">{{ $message }}</p>@enderror
</div>
