<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\IdentityCheck;
use App\Services\Biometrics\IdentityCheckService;
use App\Services\Verification\TokenVerifier;
use Illuminate\Http\Request;

class IdentityController extends Controller
{
    public function index(Request $request)
    {
        $checks = IdentityCheck::where('employer_id', (string) $request->user()->getKey())->orderByDesc('created_at')->paginate(25);

        return view('employer.identity.index', [
            'rows' => $checks->getCollection()->map->forEmployer(),
            'links' => $checks->links(),
        ]);
    }

    public function store(Request $request, IdentityCheckService $checks)
    {
        $d = $request->validate(['token_id' => ['required', 'string', 'max:40', 'regex:/\A'.trim(TokenVerifier::TOKEN_RE, '/').'\z/']]);
        $check = $checks->request($request->user(), $d['token_id']);

        return redirect()->route('employer.identity.show', $check->check_id)
            ->with('status', 'Identity check requested. The applicant has been notified to visit the desk.');
    }

    public function show(Request $request, string $checkId)
    {
        $check = IdentityCheck::where('employer_id', (string) $request->user()->getKey())->where('check_id', $checkId)->firstOrFail();

        return view('employer.identity.show', ['row' => $check->forEmployer()]);
    }
}
