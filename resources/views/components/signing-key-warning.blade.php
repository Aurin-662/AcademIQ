@php($problem = app(\App\Services\Credentials\CredentialService::class)->signingProblem(auth()->user()))
@if($problem)
    <div class="mb-4 rounded-lg border border-bad/30 bg-bad/10 p-3 text-sm text-bad" role="alert">
        <p>{{ $problem }}</p>
        @if(auth()->user()->hasRole('admin'))<p class="mt-1"><a class="underline" href="{{ route('admin.issuers') }}">Open Issuers</a></p>@endif
    </div>
@endif
