<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BiometricEnrolment;
use App\Models\IdentityCheck;
use App\Models\StudentReference;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VerificationToken;
use App\Services\Biometrics\IdentityDecision;
use App\Services\Biometrics\TemplateVault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IdentityCheckTest extends TestCase
{
    private const TOKEN = 'ACQ-AAAA-BBBB-CCCC-DDDD';

    private const PASS_SCORE = 987.654321;

    private const FAIL_SCORE = 3.987654;

    private const PASS_DISTANCE = 0.123456789;

    private const FAIL_DISTANCE = 0.498765432;

    private string $tmp;

    private User $student;

    private User $employer;

    private User $desk;

    private User $admin;

    private float $score = self::PASS_SCORE;

    private float $distance = self::PASS_DISTANCE;

    private int $quality = 90;

    private int $irisStatus = 200;

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->tmp = sys_get_temp_dir().'/bio-desk-'.Str::random(8);
        foreach (['fingerprint/sim-001/right_index__01.png', 'fingerprint/sim-001/right_thumb__01.png', 'iris/sim-001/left__01.png'] as $i => $file) {
            File::ensureDirectoryExists(dirname($this->tmp.'/'.$file));
            file_put_contents($this->tmp.'/'.$file, $this->png($i));
        }
        config([
            'academiq.biometric.simulation_path' => $this->tmp,
            'academiq.biometric.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'academiq.biometric.service_secret' => str_repeat('s', 40),
        ]);

        $this->student = $this->makeUser('student', ['name' => 'Desk Student']);
        $this->employer = $this->makeUser('employer');
        $this->desk = $this->makeUser('desk_operator', ['name' => 'Desk Operator']);
        $this->admin = $this->makeUser('admin');
        $this->enrol($this->student, 'KUET-DESK-001', 'OWN');
        $this->token(self::TOKEN, 'KUET-DESK-001');
        $this->fakeService();

        Event::listen(MessageLogged::class, fn (MessageLogged $m) => $this->logged[] = $m->message.' '.json_encode($m->context));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function png(int $shade): string
    {
        $img = imagecreatetruecolor(16, 16);
        imagefill($img, 0, 0, imagecolorallocate($img, $shade * 40, $shade * 40, $shade * 40));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function enrol(User $student, string $reference, string $mark): void
    {
        $id = (string) $student->getKey();
        StudentReference::create(['student_reference' => $reference, 'user_id' => $id, 'account_status' => 'active']);
        $templates = [
            ['modality' => 'fingerprint', 'position' => 'right_index', 'template' => base64_encode("$mark-FINGER-TEMPLATE")],
            ['modality' => 'fingerprint', 'position' => 'left_index', 'template' => base64_encode("$mark-OTHER-FINGER")],
            ['modality' => 'iris', 'position' => 'left', 'template' => ['iris_codes' => "$mark-IRIS-CODES", 'mask_codes' => 'm', 'iris_code_version' => 'v']],
            ['modality' => 'iris', 'position' => 'right', 'template' => ['iris_codes' => "$mark-RIGHT-CODES", 'mask_codes' => 'm', 'iris_code_version' => 'v']],
        ];
        BiometricEnrolment::create([
            'id' => BiometricEnrolment::idFor($id), 'student_id' => $id, 'student_reference' => $reference,
            'positions' => array_map(fn ($t) => $t['modality'].':'.$t['position'], $templates),
            'payload' => app(TemplateVault::class)->seal($id, $templates), 'simulated' => true,
            'consent_at' => now(), 'enrolled_at' => now(), 'expires_at' => now()->addYear(), 'enrolled_by' => 'issuer',
        ]);
    }

    private function token(string $tokenId, string $reference, array $overrides = []): void
    {
        VerificationToken::create($overrides + ['token_id' => $tokenId, 'student_reference' => $reference,
            'status' => 'active', 'expires_at' => now()->addMonth(), 'claims' => []]);
    }

    private function fakeService(): void
    {
        Http::swap(new Factory);
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/fp/template')) {
                return Http::response(['template' => base64_encode('PROBE-FINGER-TEMPLATE'), 'quality' => $this->quality]);
            }
            if (str_contains($r->url(), '/iris/template')) {
                return $this->irisStatus === 200
                    ? Http::response(['template' => ['iris_codes' => 'PROBE-IRIS-CODES', 'mask_codes' => 'm', 'iris_code_version' => 'v']])
                    : Http::response(['error' => 'extraction_failed'], $this->irisStatus);
            }

            return str_contains($r->url(), '/fp/compare')
                ? Http::response(['score' => $this->score])
                : Http::response(['distance' => $this->distance]);
        });
    }

    private function requestCheck(): IdentityCheck
    {
        $this->actingAs($this->employer)->post('/employer/identity-checks', ['token_id' => self::TOKEN])->assertSessionHasNoErrors();

        return IdentityCheck::orderByDesc('created_at')->firstOrFail();
    }

    private function attempt(IdentityCheck $check, array $slots = []): array
    {
        $this->actingAs($this->desk)->post('/desk/checks/'.$check->check_id, [
            'fp_person' => 'sim-001', 'iris_person' => 'sim-001',
            'slots' => array_replace(['finger' => ['sample' => 'right_index|01'], 'eye' => ['sample' => 'left|01']], $slots),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return session('identity_result');
    }

    private function comparisons(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/compare'))->count();
    }

    public function test_employer_request_notifies_the_student_once(): void
    {
        $check = $this->requestCheck();
        $this->requestCheck();

        $this->assertSame(1, IdentityCheck::count());
        $this->assertSame('pending', $check->status);
        $this->assertSame((string) $this->student->getKey(), $check->student_id);
        $this->assertSame(1, UserNotification::where('user_id', (string) $this->student->getKey())->where('type', 'biometric.check_requested')->count());
        $this->assertSame(1, AuditLog::where('action', 'biometric.check_requested')->count());
        $this->actingAs($this->employer)->get('/employer/verify/'.self::TOKEN)->assertOk()
            ->assertSee('Request identity check')->assertSee('SIMULATION MODE');
    }

    public function test_unusable_tokens_cannot_start_a_check(): void
    {
        $this->token('ACQ-EEEE-EEEE-EEEE-EEEE', 'KUET-DESK-001', ['status' => 'revoked']);
        $this->token('ACQ-FFFF-FFFF-FFFF-FFFF', 'KUET-DESK-001', ['expires_at' => now()->subDay()]);

        foreach (['ACQ-EEEE-EEEE-EEEE-EEEE', 'ACQ-FFFF-FFFF-FFFF-FFFF', 'ACQ-0000-0000-0000-0000'] as $token) {
            $this->actingAs($this->employer)->post('/employer/identity-checks', ['token_id' => $token])->assertSessionHasErrors('identity');
        }
        $this->assertSame(0, IdentityCheck::count());
    }

    public static function decisions(): array
    {
        return [
            'both pass' => [100.0, 0.20, true],
            'exactly at both limits' => [40.0, 0.35, true],
            'fingerprint just below' => [39.999, 0.20, false],
            'iris just above' => [100.0, 0.3501, false],
            'only fingerprint passes' => [500.0, 0.49, false],
            'only iris passes' => [0.0, 0.01, false],
            'both fail' => [1.0, 0.50, false],
        ];
    }

    #[DataProvider('decisions')]
    public function test_fingerprint_and_iris_must_both_pass(float $score, float $distance, bool $match): void
    {
        $this->assertSame($match, IdentityDecision::passes($score, $distance));

        $this->score = $score;
        $this->distance = $distance;
        $check = $this->requestCheck();

        $this->assertSame($match ? 'MATCH' : 'NO MATCH', $this->attempt($check)['outcome']);
        $this->assertSame($match ? 'confirmed' : 'pending', $check->refresh()->status);
        $this->assertSame($match ? 0 : 1, $check->attempts);
        $this->assertSame(2, $this->comparisons());
    }

    public function test_comparison_is_one_to_one_against_that_students_templates(): void
    {
        $other = $this->makeUser('student', ['email' => 'other@example.test']);
        $this->enrol($other, 'KUET-DESK-002', 'SOMEONE-ELSE');

        $this->attempt($this->requestCheck(), ['finger' => ['sample' => 'right_index|01'], 'eye' => ['sample' => 'left|01']]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/fp/compare') && $r['candidate'] === base64_encode('OWN-FINGER-TEMPLATE'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/iris/compare') && $r['candidate']['iris_codes'] === 'OWN-IRIS-CODES');
        $this->assertSame(2, $this->comparisons());
        Http::assertNotSent(fn (Request $r) => str_contains($r->body(), 'SOMEONE-ELSE'));
    }

    public function test_confirmed_result_reaches_the_employer(): void
    {
        $check = $this->requestCheck();
        $this->attempt($check);

        $check->refresh();
        $this->assertTrue($check->simulated);
        $this->actingAs($this->employer)->get('/employer/identity-checks/'.$check->check_id)->assertOk()
            ->assertSee('Identity confirmed')->assertSee('fingerprint+iris')->assertSee($check->decided_at->format('Y-m-d H:i'))
            ->assertSee('Yes: dataset images, not a scanner')->assertSee('SIMULATION MODE');
        $this->assertSame(1, UserNotification::where('user_id', (string) $this->employer->getKey())->where('type', 'biometric.check_result')->count());
        $this->assertStringContainsString('closed', $this->attempt($check)['message']);
    }

    public function test_third_failed_attempt_locks_the_request_for_staff_review(): void
    {
        $this->distance = self::FAIL_DISTANCE;
        $check = $this->requestCheck();

        $this->assertStringContainsString('Attempts left: 2', $this->attempt($check)['message']);
        $this->assertStringContainsString('Attempts left: 1', $this->attempt($check)['message']);
        $this->assertSame('pending', $check->refresh()->status);
        $this->assertStringContainsString('locked', $this->attempt($check)['message']);
        $this->assertSame('locked', $check->refresh()->status);
        $this->assertSame(3, $check->attempts);

        $this->distance = self::PASS_DISTANCE;
        $this->fakeService();
        $this->assertSame('NOT CHECKED', $this->attempt($check)['outcome']);
        Http::assertNothingSent();
        $this->assertSame('locked', $check->refresh()->status);

        $this->assertSame(1, AuditLog::where('action', 'biometric.check_locked')->count());
        $this->assertSame(1, UserNotification::where('user_id', (string) $this->admin->getKey())->where('type', 'biometric.review_needed')->count());
        $this->actingAs($this->employer)->get('/employer/identity-checks/'.$check->check_id)->assertSee('Identity not confirmed')->assertDontSee('locked');
        $this->actingAs($this->desk)->get('/desk/checks/'.$check->check_id)->assertSee('waits for KUET staff review')->assertDontSee('Check identity</button>', false);
    }

    public function test_poor_quality_asks_for_a_retry_without_using_an_attempt(): void
    {
        $check = $this->requestCheck();
        foreach ([[10, 200, 'fingerprint'], [90, 422, 'iris'], [10, 422, 'fingerprint and the iris']] as [$quality, $irisStatus, $named]) {
            $this->quality = $quality;
            $this->irisStatus = $irisStatus;
            for ($i = 0; $i < 2; $i++) {
                $result = $this->attempt($check);
                $this->assertSame('RETRY', $result['outcome']);
                $this->assertStringContainsString("capture the $named again", $result['message']);
            }
        }
        $this->assertSame(0, $check->refresh()->attempts);
        $this->assertSame('pending', $check->status);
        $this->assertSame(0, $this->comparisons());
        $this->assertCount(6, $check->history);
    }

    public function test_service_down_is_not_checked_and_other_flows_keep_working(): void
    {
        $check = $this->requestCheck();
        $failures = [
            'unreachable' => fn () => throw new ConnectionException('refused'),
            'error' => fn () => Http::response(['error' => 'engine_unavailable'], 503),
            'compare fails' => fn (Request $r) => match (true) {
                str_contains($r->url(), '/fp/template') => Http::response(['template' => 'eA==', 'quality' => 90]),
                str_contains($r->url(), '/iris/template') => Http::response(['template' => ['iris_codes' => 'a', 'mask_codes' => 'b']]),
                default => Http::response(['unexpected' => true]),
            },
        ];
        foreach ($failures as $name => $behaviour) {
            Http::swap(new Factory);
            Http::fake($behaviour);
            $this->assertSame('NOT CHECKED', $this->attempt($check)['outcome'], $name);
        }
        $this->assertSame(0, $check->refresh()->attempts);
        $this->assertSame('pending', $check->status);

        $this->actingAs($this->employer)->get('/employer')->assertOk();
        $this->actingAs($this->student)->get('/student')->assertOk();
        $this->actingAs($this->employer)->get('/employer/identity-checks/'.$check->check_id)->assertSee('Not checked yet');

        $this->fakeService();
        $this->assertSame('MATCH', $this->attempt($check)['outcome']);
    }

    public function test_only_enrolled_positions_can_be_checked(): void
    {
        $check = $this->requestCheck();
        $result = $this->attempt($check, ['finger' => ['sample' => 'right_thumb|01']]);

        $this->assertSame('NOT CHECKED', $result['outcome']);
        $this->assertStringContainsString('finger was not enrolled', $result['message']);
        Http::assertNothingSent();
        $this->actingAs($this->desk)->get('/desk/checks/'.$check->check_id.'?fp_person=sim-001&iris_person=sim-001')
            ->assertSee('right index · 01')->assertDontSee('right thumb');
    }

    public function test_missing_expired_or_withdrawn_data_blocks_the_check(): void
    {
        $check = $this->requestCheck();
        $blocked = function (string $message) use ($check) {
            $result = $this->attempt($check);
            $this->assertSame('NOT CHECKED', $result['outcome']);
            $this->assertStringContainsString($message, $result['message']);
        };

        VerificationToken::where('token_id', self::TOKEN)->update(['status' => 'revoked']);
        $blocked('revoked by the student');
        VerificationToken::where('token_id', self::TOKEN)->update(['status' => 'active']);

        BiometricEnrolment::forStudent($check->student_id)->update(['expires_at' => now()->subDay()]);
        $blocked('retention date');

        $this->actingAs($this->student)->delete('/student/biometrics');
        $blocked('no biometric templates');

        Http::assertNothingSent();
        $this->assertSame(0, $check->refresh()->attempts);
    }

    public function test_a_second_attempt_cannot_run_while_one_is_in_progress(): void
    {
        $check = $this->requestCheck();
        IdentityCheck::where('check_id', $check->check_id)->update(['claim' => 'someone-else', 'claimed_until' => now()->addMinute()]);

        $this->assertSame('NOT CHECKED', $this->attempt($check)['outcome']);
        Http::assertNothingSent();

        $this->travel(2)->minutes();
        $this->assertSame('MATCH', $this->attempt($check)['outcome']);
    }

    public function test_staff_can_reopen_or_close_a_locked_request_but_not_confirm_it(): void
    {
        $this->score = self::FAIL_SCORE;
        $check = $this->requestCheck();
        $url = '/admin/identity-checks/'.$check->check_id;
        $this->actingAs($this->admin)->post($url, ['action' => 'close', 'note' => 'too early'])->assertSessionHasErrors('review');

        foreach (range(1, 3) as $i) {
            $this->attempt($check);
        }
        $this->actingAs($this->admin)->get('/admin/identity-checks')->assertOk()->assertSee($check->check_id)->assertSee('NO MATCH')->assertSee('SIMULATION MODE');
        foreach ([$this->desk, $this->employer, $this->student, $this->makeUser('issuer')] as $user) {
            $this->actingAs($user)->post($url, ['action' => 'unlock', 'note' => 'x'])->assertForbidden();
        }
        $this->actingAs($this->admin)->post($url, ['action' => 'confirm', 'note' => 'x'])->assertSessionHasErrors('action');
        $this->actingAs($this->admin)->post($url, ['action' => 'unlock'])->assertSessionHasErrors('note');

        $this->actingAs($this->admin)->post($url, ['action' => 'unlock', 'note' => 'Student re-verified in person'])->assertSessionHasNoErrors();
        $this->assertSame('pending', $check->refresh()->status);
        $this->assertSame(0, $check->attempts);

        foreach (range(1, 3) as $i) {
            $this->attempt($check);
        }
        $this->actingAs($this->admin)->post($url, ['action' => 'close', 'note' => 'PRIVATE-STAFF-NOTE'])->assertSessionHasNoErrors();
        $this->assertSame('not_confirmed', $check->refresh()->status);
        $this->actingAs($this->employer)->get('/employer/identity-checks/'.$check->check_id)
            ->assertSee('Identity not confirmed')->assertDontSee('PRIVATE-STAFF-NOTE');
        $this->actingAs($this->student)->get('/student/biometrics')->assertSee('Identity not confirmed')->assertDontSee('PRIVATE-STAFF-NOTE');
        $this->assertSame(1, AuditLog::where('action', 'biometric.review_closed')->count());
        $this->assertSame(1, AuditLog::where('action', 'biometric.review_unlocked')->count());
    }

    public function test_employer_sees_only_the_permitted_fields_of_their_own_checks(): void
    {
        $this->distance = self::FAIL_DISTANCE;
        $check = $this->requestCheck();
        $this->attempt($check);

        $this->assertSame(['check_id', 'token_id', 'requested_at', 'result', 'confirmed', 'method', 'time', 'simulated'],
            array_keys($check->refresh()->forEmployer()));
        foreach (['/employer/identity-checks', '/employer/identity-checks/'.$check->check_id] as $url) {
            $this->actingAs($this->employer)->get($url)->assertOk()->assertSee('Not checked yet')
                ->assertDontSee('NO MATCH')->assertDontSee('Desk Student')->assertDontSee('KUET-DESK-001')
                ->assertDontSee('Attempts')->assertDontSee('Desk Operator');
        }
        $other = $this->makeUser('employer', ['email' => 'rival@example.test']);
        $this->actingAs($other)->get('/employer/identity-checks/'.$check->check_id)->assertNotFound();
        $this->actingAs($other)->get('/employer/identity-checks')->assertDontSee($check->check_id);
    }

    public function test_desk_role_is_limited_and_provisioned_by_admin_only(): void
    {
        $check = $this->requestCheck();
        $this->actingAs($this->desk)->get('/dashboard')->assertRedirect('/desk');
        $this->actingAs($this->desk)->get('/desk')->assertOk()->assertSee($check->check_id)->assertSee('Desk Student');
        foreach (['/admin', '/employer', '/student', '/issuer/biometrics', '/student/biometrics'] as $url) {
            $this->actingAs($this->desk)->get($url)->assertForbidden();
        }
        foreach ([$this->admin, $this->employer, $this->student, $this->makeUser('issuer')] as $user) {
            $this->actingAs($user)->get('/desk')->assertForbidden();
            $this->actingAs($user)->post('/desk/checks/'.$check->check_id)->assertForbidden();
        }

        $this->actingAs($this->admin)->post('/admin/users', ['name' => 'New Desk', 'email' => 'newdesk@example.test',
            'role' => 'desk_operator', 'password' => 'a-long-password-1'])->assertSessionHasNoErrors();
        $this->assertSame('desk_operator', User::where('email', 'newdesk@example.test')->value('role'));

        auth()->logout();
        $this->post('/register', ['name' => 'Self', 'email' => 'self@example.test', 'role' => 'desk_operator',
            'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])->assertSessionHasErrors('role');
    }

    public function test_no_scores_images_or_templates_in_responses_logs_or_database(): void
    {
        $check = $this->requestCheck();
        $responses = '';
        foreach ([[self::FAIL_SCORE, self::FAIL_DISTANCE], [self::PASS_SCORE, self::PASS_DISTANCE]] as [$score, $distance]) {
            [$this->score, $this->distance] = [$score, $distance];
            $this->attempt($check);
            $responses .= json_encode(session()->all());
            $responses .= $this->actingAs($this->desk)->get('/desk/checks/'.$check->check_id)->getContent();
        }
        foreach ([[$this->employer, '/employer/identity-checks/'.$check->check_id], [$this->student, '/student/biometrics'],
            [$this->admin, '/admin/identity-checks'], [$this->admin, '/admin/audit?group=biometric']] as [$user, $url]) {
            $responses .= $this->actingAs($user)->get($url)->assertOk()->getContent();
        }

        $database = '';
        $mongo = DB::connection('mongodb')->getDatabase();
        foreach ($mongo->listCollectionNames() as $name) {
            $database .= json_encode($mongo->selectCollection($name)->find()->toArray());
        }
        $this->assertStringContainsString($check->check_id, $database);

        $needles = ['987.65', '3.98765', '0.12345', '0.49876', 'PROBE-FINGER', base64_encode('PROBE-FINGER-TEMPLATE'), 'PROBE-IRIS',
            'OWN-FINGER', base64_encode('OWN-FINGER-TEMPLATE'), 'OWN-IRIS', base64_encode($this->png(0))];
        $everything = $responses.$database.implode("\n", $this->logged);
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $everything);
        }
    }
}
