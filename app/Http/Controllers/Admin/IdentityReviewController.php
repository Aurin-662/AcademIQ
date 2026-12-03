<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\IdentityCheck;
use App\Models\User;
use App\Services\Biometrics\IdentityCheckService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class IdentityReviewController extends Controller
{
    public function index()
    {
        $locked = IdentityCheck::where('status', 'locked')->orderBy('decided_at')->get();
        $ids = $locked->flatMap(fn (IdentityCheck $c) => array_merge([$c->student_id], array_column($c->history ?? [], 'operator_id')))->unique()->values()->all();

        return view('admin.identity', [
            'locked' => $locked,
            'names' => User::whereIn('_id', $ids)->get()->mapWithKeys(fn (User $u) => [(string) $u->getKey() => $u->name]),
        ]);
    }

    public function review(Request $request, IdentityCheckService $checks, string $checkId)
    {
        $d = $request->validate(['action' => ['required', Rule::in(['unlock', 'close'])], 'note' => ['required', 'string', 'max:500']]);
        $checks->review(IdentityCheck::where('check_id', $checkId)->firstOrFail(), $request->user(), $d['action'], $d['note']);

        return redirect()->route('admin.identity')->with('status', $d['action'] === 'unlock' ? 'Request reopened.' : 'Request closed as not confirmed.');
    }
}
