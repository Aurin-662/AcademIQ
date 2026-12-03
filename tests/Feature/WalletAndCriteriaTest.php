<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Credential;
use App\Models\CredentialDelivery;
use App\Models\EmployerProfile;
use App\Models\ProofResult;
use App\Models\ProofSubmission;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VerificationKey;
use App\Models\VerificationRequest;
use App\Services\Credentials\CredentialService;
use App\Services\Credentials\IssuerService;
use App\Services\Reports\ReportService;
use App\Services\Verification\ClaimDescriber;
use App\Services\Verification\RequestCollector;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WalletAndCriteriaTest extends TestCase
{
    private const PASSWORD = 'correct-horse-battery';

    private User $admin;
    private User $student;
    private User $employer;
    private \OpenSSLAsymmetricKey $priv;
    private Credential $cred;
    private array $pkg;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academiq.issuer_key_path' => storage_path('app/issuer-keys-test')]);
        $this->admin = $this->makeUser('admin');
        app(IssuerService::class)->authorize($this->admin, 'Dr. Test', 'Controller');
        foreach (['credential', 'claimset'] as $circuit) {
            VerificationKey::create(['circuit_id' => $circuit, 'circuit_version' => 1, 'proof_system' => 'groth16', 'status' => 'active', 'activated_at' => now(),
                'verification_key' => json_decode(file_get_contents(base_path("zkp/verification-keys/{$circuit}_v1.vkey.json")), true)]);
        }

        $this->student = $this->makeUser('student', ['email' => 'w1@example.test']);
        $this->priv = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        StudentProfile::create(['user_id' => (string) $this->student->getKey(), 'student_reference' => '2207001']);
        StudentReference::create(['student_reference' => '2207001', 'user_id' => (string) $this->student->getKey(), 'account_status' => 'active',
            'wallet_public_key' => $this->publicKey($this->priv)]);
        $this->cred = app(CredentialService::class)->issue($this->admin, ['student_reference' => '2207001', 'cgpa' => '3.52', 'programme_code' => 1, 'degree_category' => 1, 'institution_code' => 1, 'passing_year' => 2025, 'issue_date' => '2026-06-01']);
        $this->pkg = $this->openPackage();

        $this->employer = $this->makeUser('employer', ['email' => 'boss@example.test']);
        EmployerProfile::create(['user_id' => (string) $this->employer->getKey(), 'company_name' => 'Acme']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob(storage_path('app/issuer-keys-test/*.key')) ?: []);
        parent::tearDown();
    }

    private function publicKey(\OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return base64_encode("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
    }

    private function openPackage(): array
    {
        $env = CredentialDelivery::where('credential_id', $this->cred->credential_id)->orderByDesc('version')->first()->envelope;
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').base64_decode($env['epk']);
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64)."-----END PUBLIC KEY-----\n";
        $key = hash_hkdf('sha256', openssl_pkey_derive(openssl_pkey_get_public($pem), $this->priv, 32), 32, 'academiq-delivery-v1', '');
        $ct = base64_decode($env['ct']);

        return json_decode(openssl_decrypt(substr($ct, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, base64_decode($env['iv']), substr($ct, -16)), true);
    }

    private function replaceKey(array $o = [])
    {
        $new = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);

        return $this->actingAs($this->student)->postJson('/student/wallet/key', $o + ['public_key_b64' => $this->publicKey($new), 'replace' => true, 'password' => self::PASSWORD]);
    }

    private function marker(string $html): string
    {
        preg_match('/<meta name="wallet-session" content="([^"]*)">/', $html, $m);
        $this->assertNotEmpty($m, 'wallet-session meta tag missing');

        return $m[1];
    }

    public function test_wallet_marker_is_stable_within_a_sign_in_and_new_after_it(): void
    {
        $this->post('/login', ['email' => 'w1@example.test', 'password' => self::PASSWORD]);
        $first = $this->marker($this->get('/student/wallet')->assertOk()->getContent());
        $this->assertStringStartsWith($this->student->getKey().':', $first);
        $this->assertSame($first, $this->marker($this->get('/student')->getContent()));
        $this->assertSame($first, $this->marker($this->get('/about')->getContent()));

        $this->post('/logout');
        $this->assertSame('', $this->marker($this->get('/login')->assertOk()->getContent()));
        $this->post('/login', ['email' => 'w1@example.test', 'password' => self::PASSWORD]);
        $this->assertNotSame($first, $this->marker($this->get('/student/wallet')->getContent()));
    }

    public function test_only_students_get_a_wallet_marker(): void
    {
        $this->assertSame('', $this->marker($this->actingAs($this->employer)->get('/employer')->getContent()));
        $this->assertSame('', $this->marker($this->actingAs($this->admin)->get('/admin')->getContent()));
    }

    public function test_wallet_pages_carry_the_account_and_registered_key(): void
    {
        foreach (['/student/wallet', '/student/tokens/new', '/student'] as $url) {
            $html = $this->actingAs($this->student)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('x-data="wallet(', $html, $url);
            $this->assertStringContainsString((string) $this->student->getKey(), $html, $url);
        }
        $this->actingAs($this->student)->get('/student/wallet')->assertSee('Forgot your passphrase?');
    }

    public function test_replacing_the_wallet_key_needs_the_account_password(): void
    {
        $before = StudentReference::first()->wallet_public_key;
        $this->replaceKey(['password' => ''])->assertStatus(422);
        $this->replaceKey(['password' => 'not-my-password'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertSame($before, StudentReference::first()->wallet_public_key);
        $this->assertSame(1, CredentialDelivery::count());
        $this->assertFalse($this->cred->fresh()->needsReissue());
    }

    public function test_reset_flags_credentials_tells_staff_and_reissue_clears_it(): void
    {
        $new = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->replaceKey(['public_key_b64' => $this->publicKey($new)])->assertOk()->assertJson(['reissue_requested' => 1]);

        $this->assertSame(0, CredentialDelivery::count());
        $this->assertTrue($this->cred->fresh()->needsReissue());
        $this->assertSame(1, UserNotification::where('user_id', (string) $this->admin->getKey())->where('type', 'reissue_requested')->count());
        $this->assertSame(1, UserNotification::where('user_id', (string) $this->student->getKey())->where('type', 'wallet_replaced')->count());
        $this->actingAs($this->student)->getJson('/student/wallet/credentials')->assertJsonPath('0.needs_reissue', true);
        $this->actingAs($this->student)->get('/student')->assertSee('re-issue 1 credential');
        $this->actingAs($this->admin)->get('/admin/credentials')->assertSee('Re-issue requested');
        $this->actingAs($this->admin)->get('/admin/credentials/'.$this->cred->credential_id)->assertSee('replaced their wallet key');

        app(CredentialService::class)->update($this->admin, $this->cred->credential_id, ['cgpa' => '3.52', 'programme_code' => 1, 'degree_category' => 1, 'issue_date' => '2026-07-01']);
        $this->assertFalse($this->cred->fresh()->needsReissue());
        $this->priv = $new;
        $this->assertSame(2, $this->openPackage()['credential_version']);
        $this->actingAs($this->admin)->get('/admin/credentials')->assertDontSee('Re-issue requested');
    }

    public function test_first_key_registration_needs_no_password_and_flags_nothing(): void
    {
        StudentReference::first()->update(['wallet_public_key' => null]);
        $this->actingAs($this->student)->get('/student')->assertSee('Set up your wallet');
        $this->actingAs($this->student)->postJson('/student/wallet/key', ['public_key_b64' => $this->publicKey($this->priv)])->assertOk()->assertJson(['reissue_requested' => 0]);
        $this->assertFalse($this->cred->fresh()->needsReissue());
    }

    public function test_dashboard_shows_waiting_deliveries(): void
    {
        $this->actingAs($this->student)->get('/student')->assertSee('1 credential delivery waiting');
        CredentialDelivery::query()->delete();
        $this->actingAs($this->student)->get('/student')->assertDontSee('waiting for your wallet');
    }

    private function ask(array $criteria)
    {
        return $this->actingAs($this->employer)->post('/employer/requests', ['student_reference' => '2207001', 'academic_kind' => 'combined'] + $criteria);
    }

    private function consentedRequest(array $criteria): VerificationRequest
    {
        $this->ask($criteria)->assertSessionHasNoErrors();
        $r = VerificationRequest::orderByDesc('created_at')->orderByDesc('_id')->first();
        $this->actingAs($this->student)->post("/student/requests/{$r->request_id}/decision", ['decision' => 'approve', 'scope' => ['academic' => '1']])->assertSessionHasNoErrors();

        return $r->fresh();
    }

    private function instruction(VerificationRequest $r): array
    {
        return $this->actingAs($this->student)->getJson("/student/verify/{$r->request_id}/instruction")->assertOk()->json();
    }

    private function prove(array $instr): array
    {
        $f = $this->pkg['fields'];
        $names = ['bind', 'sel_cgpa', 'sel_year', 'sel_inst', 'sel_deg', 'sel_prog', 'rev_cgpa', 'year_lo', 'year_hi', 'inst_expected', 'deg_expected', 'prog_expected'];
        $input = ['credential_id' => $f[0], 'student_reference' => $f[1], 'cgpa_x100' => $f[2], 'programme_code' => $f[3], 'degree_category' => $f[4], 'issue_date' => $f[5], 'credential_version' => $f[6], 'salt' => $f[7],
            'institution_code' => (string) $this->pkg['profile']['institution_code'], 'passing_year' => (string) $this->pkg['profile']['passing_year'],
            'R8x' => $this->pkg['signature_v2']['R8'][0], 'R8y' => $this->pkg['signature_v2']['R8'][1], 'S' => $this->pkg['signature_v2']['S'],
            'commitment_v2' => $this->pkg['commitment_v2'], 'Ax' => $this->pkg['issuer']['pub'][0], 'Ay' => $this->pkg['issuer']['pub'][1]] + array_combine($names, $instr['public_inputs']);
        $p = new Process(['node', base_path('zkp/tools/prove.mjs')], base_path(), null, json_encode(['input' => $input, 'wasm' => base_path('public/zkp/claimset_v1.wasm'), 'zkey' => base_path('public/zkp/claimset_v1.zkey')]), 120);
        $p->mustRun();

        return json_decode($p->getOutput(), true);
    }

    private function submit(VerificationRequest $r, array $proof)
    {
        return $this->actingAs($this->student)->postJson('/student/proofs', ['request_id' => $r->request_id, 'credential_id' => $this->cred->credential_id, 'circuit_version' => 1,
            'proof' => $proof['proof'], 'public_signals' => $proof['publicSignals']]);
    }

    public function test_combined_request_is_validated(): void
    {
        $this->ask([])->assertSessionHasErrors('academic_kind');
        $this->ask(['combined_cgpa' => '3.10'])->assertSessionHasErrors('combined_cgpa');
        $this->ask(['combined_year_from' => 2025, 'combined_year_to' => 2020])->assertSessionHasErrors('combined_year_to');
        $this->ask(['combined_year_from' => 1900])->assertSessionHasErrors('combined_year_from');
        $this->ask(['combined_department' => 99])->assertSessionHasErrors('combined_department');
        $this->assertSame(0, VerificationRequest::count());
        $this->actingAs($this->employer)->get('/employer/requests/new')->assertOk()->assertSee('Several criteria together')->assertSee('Building Engineering');
    }

    public function test_combined_request_needs_the_claimset_key(): void
    {
        VerificationKey::where('circuit_id', 'claimset')->update(['status' => 'retired']);
        $this->ask(['combined_cgpa' => '3.00'])->assertSessionHasErrors('academic_kind');
    }

    public function test_consent_screen_lists_each_criterion_and_what_is_shared(): void
    {
        $this->ask(['combined_cgpa' => '3.00', 'combined_year_from' => 2024, 'combined_department' => 1, 'combined_degree' => 1, 'combined_institution' => 1])->assertSessionHasNoErrors();
        $r = VerificationRequest::first();
        $this->assertSame(ClaimDescriber::COMBINED, $r->requested_checks['academic']['claim_type']);
        $this->assertSame(['cgpa', 'year', 'institution', 'degree', 'department'], array_column($r->requested_checks['academic']['criteria'], 'key'));
        $this->actingAs($this->student)->get("/student/requests/{$r->request_id}")->assertOk()
            ->assertSee('CGPA at least 3.00')->assertSee('Passing year 2024 or later')->assertSee('Department is Computer Science')
            ->assertSee('one by one')->assertSee('fixed levels');
    }

    public function test_all_criteria_met_gives_a_verified_result_per_criterion(): void
    {
        $r = $this->consentedRequest(['combined_cgpa' => '3.50', 'combined_year_from' => 2024, 'combined_year_to' => 2026, 'combined_department' => 1]);
        $this->actingAs($this->student)->get("/student/verify/{$r->request_id}")->assertOk()->assertSee('CGPA at least 3.50')->assertSee('Passing year between 2024 and 2026');
        $instr = $this->instruction($r);
        $this->assertSame('combined', $instr['mode']);
        $this->assertStringContainsString('claimset', $instr['zkey_url']);
        $proof = $this->prove($instr);
        $this->submit($r, $proof)->assertOk()->assertJson(['result' => 'TRUE']);

        $r->refresh();
        $this->assertSame('completed', $r->request_status);
        $this->assertSame(['PASS', 'PASS', 'PASS'], array_column($r->academic_breakdown, 'result'));
        $rows = app(RequestCollector::class)->summary($r);
        $this->assertSame(['verified', 'verified', 'verified'], array_column($rows, 'status'));
        $this->assertSame('Verified', app(ReportService::class)->collect($r)['overall']);

        $stored = json_encode(ProofResult::all()->toArray()).json_encode(ProofSubmission::all()->toArray()).json_encode(VerificationRequest::all()->toArray()).json_encode(AuditLog::all()->toArray());
        foreach (['pi_a', 'publicSignals', $this->pkg['salt'], '3.52', '352'.'"'] as $needle) {
            $this->assertStringNotContainsString($needle, $stored);
        }
    }

    public function test_an_unmet_criterion_is_reported_without_revealing_values(): void
    {
        $r = $this->consentedRequest(['combined_cgpa' => '3.75', 'combined_year_from' => 2024, 'combined_department' => 2]);
        $this->submit($r, $this->prove($this->instruction($r)))->assertOk()->assertJson(['result' => 'FALSE', 'category' => 'criteria_not_met']);

        $r->refresh();
        $this->assertSame(['FAIL', 'PASS', 'FAIL'], array_column($r->academic_breakdown, 'result'));
        $this->assertSame(['not met', 'verified', 'not met'], array_column(app(RequestCollector::class)->summary($r), 'status'));
        $report = app(ReportService::class)->collect($r);
        $this->assertSame('Not verified', $report['overall']);
        $this->assertSame('Not met (zero-knowledge proof)', $report['outcomes'][0]['result']);
        $this->actingAs($this->employer)->get("/employer/requests/{$r->request_id}")->assertOk()->assertSee('CGPA at least 3.75')->assertSee('Not met')->assertDontSee('3.52');
    }

    public function test_proof_for_weaker_criteria_or_another_request_is_rejected(): void
    {
        $strict = $this->consentedRequest(['combined_cgpa' => '3.75']);
        $easy = $this->consentedRequest(['combined_cgpa' => '3.00']);

        $weaker = $this->instruction($strict);
        $weaker['public_inputs'][1] = '0';
        $this->submit($strict, $this->prove($weaker))->assertForbidden()->assertJson(['category' => 'request_binding_mismatch']);
        $this->submit($strict, $this->prove($this->instruction($easy)))->assertForbidden()->assertJson(['category' => 'request_binding_mismatch']);
        $this->assertSame('pending', $strict->fresh()->academic_state);
        $this->assertSame(0, ProofResult::count());
    }

    public function test_tampered_combined_proof_and_revoked_credential_give_no_breakdown(): void
    {
        $r = $this->consentedRequest(['combined_cgpa' => '3.00']);
        $proof = $this->prove($this->instruction($r));
        $proof['publicSignals'][0] = '0';
        $this->submit($r, $proof)->assertOk()->assertJson(['result' => 'FALSE', 'category' => 'invalid_proof']);
        $this->assertNull($r->fresh()->academic_breakdown);

        $r2 = $this->consentedRequest(['combined_cgpa' => '3.00']);
        $proof = $this->prove($this->instruction($r2));
        app(CredentialService::class)->revoke($this->admin, $this->cred->credential_id, 'Issued in error');
        $this->submit($r2, $proof)->assertOk()->assertJson(['result' => 'FALSE', 'category' => 'credential_revoked']);
        $this->assertNull($r2->fresh()->academic_breakdown);
        $this->assertCount(1, app(RequestCollector::class)->summary($r2->fresh()));
    }

    public function test_proving_still_needs_consent(): void
    {
        $r = $this->consentedRequest(['combined_cgpa' => '3.00']);
        $proof = $this->prove($this->instruction($r));
        ConsentRecord::where('request_id', $r->request_id)->update(['revoked_at' => now()]);
        $this->actingAs($this->student)->getJson("/student/verify/{$r->request_id}/instruction")->assertNotFound();
        $this->submit($r, $proof)->assertForbidden()->assertJson(['category' => 'not_authorized']);
    }
}
