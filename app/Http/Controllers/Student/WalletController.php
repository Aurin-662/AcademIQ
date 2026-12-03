<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Credential;
use App\Models\CredentialDelivery;
use App\Models\AuthorizedIssuer;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use App\Services\Notifier;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class WalletController extends Controller
{
    private function ref(Request $r): StudentReference
    {
        $sr = StudentProfile::where('user_id', (string) $r->user()->getKey())->value('student_reference');

        return StudentReference::where('student_reference', $sr)->firstOrFail();
    }

    public function index(Request $request)
    {
        return view('student.wallet', ['ref' => $this->ref($request)]);
    }

    public function setKey(Request $request)
    {
        $d = $request->validate(['public_key_b64' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9+\/=]+$/'], 'replace' => ['nullable', 'boolean']]);
        $ref = $this->ref($request);
        if ($ref->wallet_public_key && ! $request->boolean('replace')) {
            return response()->json(['message' => 'Wallet key already registered.'], 409);
        }
        if (strlen(base64_decode($d['public_key_b64'], true) ?: '') !== 65) {
            return response()->json(['message' => 'Invalid public key.'], 422);
        }
        $replacing = (bool) $ref->wallet_public_key;
        if ($replacing) {
            $request->validate(['password' => ['required', 'string', 'max:200', 'current_password']], [
                'password.required' => 'Enter your account password to replace the wallet key.',
                'password.current_password' => 'Your account password is not correct.',
            ]);
            CredentialDelivery::where('student_reference', $ref->student_reference)->whereNull('delivered_at')->delete();
        }
        $ref->update(['wallet_public_key' => $d['public_key_b64']]);
        $waiting = $replacing ? $this->requestReissue($ref) : 0;
        AuditLogger::log('wallet.key_registered', 'student_reference', $ref->student_reference, ['replaced' => $replacing, 'reissue_requested' => $waiting]);

        return response()->json(['ok' => true, 'reissue_requested' => $waiting]);
    }

    private function requestReissue(StudentReference $ref): int
    {
        $active = Credential::where('student_reference', $ref->student_reference)->where('credential_status', 'active');
        $count = (clone $active)->count();
        if ($count === 0) {
            return 0;
        }
        $active->update(['reissue_requested_at' => now()]);
        foreach (User::whereIn('role', ['admin', 'issuer'])->where('is_active', true)->get() as $staff) {
            Notifier::send((string) $staff->getKey(), 'reissue_requested', 'Re-issue needed: roll '.$ref->student_reference,
                'The student replaced their wallet key. Check who is asking, then issue a new version of '.$count.' credential(s).', route('admin.credentials'));
        }
        Notifier::send($ref->user_id, 'wallet_replaced', 'Your wallet key was replaced',
            'KUET was asked to re-issue '.$count.' credential(s). If you did not do this, change your password and tell KUET.', route('student.wallet.index'));

        return $count;
    }

    public function key(Request $request)
    {
        return response()->json(['public_key_b64' => $this->ref($request)->wallet_public_key]);
    }

    public function deliveries(Request $request)
    {
        return response()->json(CredentialDelivery::where('student_reference', $this->ref($request)->student_reference)->whereNull('delivered_at')->get()
            ->map(fn ($d) => ['id' => (string) $d->getKey(), 'credential_id' => $d->credential_id, 'version' => $d->version, 'envelope' => $d->envelope]));
    }

    public function ack(Request $request, string $id)
    {
        $d = CredentialDelivery::where('student_reference', $this->ref($request)->student_reference)->findOrFail($id);
        $d->delete();
        AuditLogger::log('wallet.package_received', 'credential', $d->credential_id, ['version' => $d->version]);

        return response()->json(['ok' => true]);
    }

    public function credentials(Request $request)
    {
        $ref = $this->ref($request);

        return response()->json(Credential::where('student_reference', $ref->student_reference)->orderBy('created_at', 'desc')->get()->map(fn ($c) => $this->meta($c)));
    }

    public function show(Request $request, string $credentialId)
    {
        $c = Credential::where('credential_id', $credentialId)->firstOrFail();
        Gate::authorize('view', $c);

        return view('student.credential', ['credential' => $c, 'meta' => $this->meta($c), 'programmes' => config('academiq.programmes'), 'degrees' => config('academiq.degrees')]);
    }

    private function meta(Credential $c): array
    {
        $issuer = AuthorizedIssuer::where('issuer_id', $c->issuer_id)->first();

        return ['credential_id' => $c->credential_id, 'status' => $c->credential_status, 'version' => $c->current_version, 'issue_date' => $c->issue_date, 'commitment' => $c->commitment, 'needs_reissue' => $c->needsReissue(),
            'issuer' => $issuer ? $issuer->name.' ('.$issuer->designation.')' : $c->issuer_id, 'revoked_at' => $c->revoked_at?->toIso8601String(), 'revocation_reason' => $c->revocation_reason];
    }
}
