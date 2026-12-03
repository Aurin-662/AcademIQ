<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BiometricEnrolment;
use App\Models\IdentityCheck;
use App\Models\StudentReference;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VerificationToken;
use App\Services\Credentials\IssuerService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IdentityDemoTest extends TestCase
{
    private const PASS_SCORE = 987.654321;

    private const FAIL_SCORE = 3.987654;

    private const PASS_DISTANCE = 0.123456789;

    private const FAIL_DISTANCE = 0.498765432;

    private const FILES = [
        'fingerprint/demo-001/right_index__01.png', 'fingerprint/demo-001/right_index__02.png', 'fingerprint/demo-001/right_index__poor-blur.png',
        'fingerprint/demo-001/left_index__01.png', 'fingerprint/demo-001/left_index__02.png',
        'fingerprint/demo-002/right_index__01.png', 'fingerprint/demo-002/right_index__poor-blur.png',
        'iris/demo-001/left__01.png', 'iris/demo-001/left__02.png', 'iris/demo-001/left__poor-blur.png', 'iris/demo-001/right__01.png',
        'iris/demo-002/left__01.png', 'iris/demo-002/left__poor-blur.png',
    ];

    private string $tmp;

    private User $issuer;

    private User $desk;

    private User $student;

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->tmp = sys_get_temp_dir().'/bio-demo-'.Str::random(8);
        foreach (self::FILES as $i => $file) {
            File::ensureDirectoryExists(dirname($this->tmp.'/'.$file));
            file_put_contents($this->tmp.'/'.$file, $this->png($i));
        }
        file_put_contents($this->tmp.'/secret.png', $this->png(99));
        config([
            'academiq.biometric.simulation_path' => $this->tmp,
            'academiq.biometric.capture_mode' => 'simulation',
            'academiq.biometric.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'academiq.biometric.service_secret' => str_repeat('s', 40),
            'academiq.issuer_key_path' => $this->tmp.'/keys',
        ]);
        $this->fakeService();

        $this->issuer = $this->makeUser('issuer');
        app(IssuerService::class)->authorize($this->issuer, 'Demo', 'Registrar');
        $this->desk = $this->makeUser('desk_operator');
        $this->student = $this->makeUser('student', ['name' => 'Owner Student']);
        StudentReference::create(['student_reference' => 'KUET-DEMO-001', 'user_id' => (string) $this->student->getKey(), 'account_status' => 'active']);
        $this->actingAs($this->issuer)->post('/issuer/biometrics/KUET-DEMO-001', [
            'fp_person' => 'demo-001', 'iris_person' => 'demo-001', 'consent' => '1', 'slots' => [
                'finger1' => ['sample' => 'right_index|01'], 'finger2' => ['sample' => 'left_index|01'],
                'eye_left' => ['sample' => 'left|01'], 'eye_right' => ['sample' => 'right|01'],
            ]])->assertSessionHasNoErrors();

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
        imagefill($img, 0, 0, imagecolorallocate($img, $shade * 2, $shade * 2, $shade * 2));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function fakeService(): void
    {
        Http::swap(new Factory);
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/template')) {
                $name = collect(self::FILES)->first(fn (string $f) => file_get_contents($this->tmp.'/'.$f) === $r->body());
                $finger = str_contains($r->url(), '/fp/');
                if (str_contains($name, 'poor')) {
                    return $finger ? Http::response(['template' => base64_encode('x'), 'quality' => 5]) : Http::response(['error' => 'extraction_failed'], 422);
                }

                return $finger
                    ? Http::response(['template' => base64_encode($name), 'quality' => 90])
                    : Http::response(['template' => ['iris_codes' => $name, 'mask_codes' => 'm', 'iris_code_version' => 'v']]);
            }
            $probe = $r['probe'];
            if (str_contains($r->url(), '/fp/compare')) {
                return Http::response(['score' => str_contains(base64_decode($probe), 'demo-001') ? self::PASS_SCORE : self::FAIL_SCORE]);
            }

            return Http::response(['distance' => str_contains($probe['iris_codes'], 'demo-001') ? self::PASS_DISTANCE : self::FAIL_DISTANCE]);
        });
    }

    private function run_demo(string $fpPerson, string $finger, string $irisPerson, string $eye, array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->desk)->post('/identity-demo', $extra + [
            'student' => 'KUET-DEMO-001', 'fp_person' => $fpPerson, 'iris_person' => $irisPerson,
            'slots' => ['finger' => ['sample' => $finger], 'eye' => ['sample' => $eye]],
        ]);
    }

    private function realCheck(array $attributes = []): IdentityCheck
    {
        return IdentityCheck::create($attributes + ['check_id' => 'IDC-ABCDEFGHIJ', 'token_id' => 'ACQ-AAAA-BBBB-CCCC-DDDD',
            'student_id' => (string) $this->student->getKey(), 'student_reference' => 'KUET-DEMO-001', 'employer_id' => 'e', 'company_name' => 'Co',
            'status' => 'pending', 'attempts' => 2, 'history' => [], 'reviews' => [], 'claim' => null, 'claimed_until' => now()->subMinute(), 'decided_at' => null, 'simulated' => true]);
    }

    public function test_enrolment_records_which_dataset_files_were_used(): void
    {
        $sources = collect(BiometricEnrolment::sole()->dataset_sources)->keyBy('key');
        $this->assertCount(4, $sources);
        $this->assertSame('demo-001', $sources['fingerprint:right_index']['person']);
        $this->assertSame('01', $sources['iris:left']['sample']);
    }

    public function test_both_roles_see_the_page_with_banner_thumbnails_and_honest_text(): void
    {
        foreach ([$this->desk, $this->issuer] as $user) {
            $this->actingAs($user)->get('/identity-demo')->assertOk()
                ->assertSee('SIMULATION MODE')->assertSee('Enrolled at KUET')->assertSee('Presented at the company')
                ->assertSee('Owner Student')->assertSee('identity-demo/image/fingerprint/demo-001/right_index/01')
                ->assertSee('identity-demo/image/iris/demo-001/left/01')
                ->assertSee('says nothing about real accuracy')->assertSee('zero-knowledge proof')
                ->assertDontSee('type="file"', false);
        }
        $this->actingAs($this->desk)->get('/desk')->assertSee('Identity match demo');
        $this->actingAs($this->issuer)->get('/admin')->assertSee('Identity match demo');
    }

    public function test_only_enrolled_students_are_listed(): void
    {
        $other = $this->makeUser('student', ['name' => 'Never Enrolled', 'email' => 'n@example.test']);
        StudentReference::create(['student_reference' => 'KUET-NONE', 'user_id' => (string) $other->getKey(), 'account_status' => 'active']);

        $this->actingAs($this->desk)->get('/identity-demo')->assertSee('KUET-DEMO-001')->assertDontSee('KUET-NONE');
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02', ['student' => 'KUET-NONE'])->assertNotFound();
    }

    public function test_genuine_capture_matches_and_shows_score_and_threshold(): void
    {
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertOk()
            ->assertSeeInOrder(['Overall', 'MATCH', 'Original owner confirmed'])
            ->assertSee('score 987.7 / threshold 40')->assertSee('distance 0.123 / threshold 0.35')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_impostor_does_not_match(): void
    {
        $this->run_demo('demo-002', 'right_index|01', 'demo-002', 'left|01')->assertOk()
            ->assertSee('NO MATCH')->assertSee('Not the credential owner')
            ->assertSee('score 4.0 / threshold 40')->assertSee('distance 0.499 / threshold 0.35');
    }

    public function test_one_matching_modality_is_not_enough(): void
    {
        $this->run_demo('demo-001', 'right_index|02', 'demo-002', 'left|01')->assertSee('Not the credential owner');
        $this->run_demo('demo-002', 'right_index|01', 'demo-001', 'left|02')->assertSee('Not the credential owner');
    }

    public static function poorCaptures(): array
    {
        return ['poor finger' => ['right_index|poor-blur', 'left|02'], 'poor eye' => ['right_index|02', 'left|poor-blur'], 'both' => ['right_index|poor-blur', 'left|poor-blur']];
    }

    #[DataProvider('poorCaptures')]
    public function test_poor_capture_is_retry_and_uses_no_attempt(string $finger, string $eye): void
    {
        $this->realCheck();

        $this->run_demo('demo-001', $finger, 'demo-001', $eye)->assertOk()
            ->assertSee('RETRY')->assertSee('Retake the capture')->assertSee('image too poor to compare');
        $this->assertSame(2, IdentityCheck::sole()->attempts);
    }

    public function test_demo_runs_never_touch_real_checks_attempts_or_lockouts(): void
    {
        $before = $this->realCheck()->fresh()->getAttributes();
        VerificationToken::create(['token_id' => 'ACQ-AAAA-BBBB-CCCC-DDDD', 'student_reference' => 'KUET-DEMO-001', 'status' => 'active', 'expires_at' => now()->addDay(), 'claims' => []]);
        $notifications = UserNotification::count();

        foreach (range(1, 4) as $_) {
            $this->run_demo('demo-002', 'right_index|01', 'demo-002', 'left|01')->assertSee('NO MATCH');
        }
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertSee('Original owner confirmed');

        $this->assertSame(1, IdentityCheck::count());
        $this->assertEquals($before, IdentityCheck::sole()->getAttributes());
        $this->assertSame($notifications, UserNotification::count());
        $this->assertSame(0, AuditLog::whereIn('action', ['biometric.attempt', 'biometric.check_locked'])->count());
    }

    public function test_each_run_is_audited_without_images_templates_or_values(): void
    {
        $this->run_demo('demo-002', 'right_index|01', 'demo-002', 'left|01');

        $entry = AuditLog::where('action', 'biometric.demo_run')->sole();
        $this->assertSame((string) $this->desk->getKey(), (string) $entry->actor_id);
        $this->assertSame('KUET-DEMO-001', $entry->entity_reference);
        $this->assertSame('NO MATCH', $entry->event_metadata['outcome']);
        $this->assertSame('right_index demo-002/01', $entry->event_metadata['probe']['fingerprint']);
        $this->assertTrue($entry->event_metadata['demo']);
        $dump = json_encode($entry->getAttributes());
        foreach (['987.65', '3.98', '0.123', '0.498', 'iris_codes', 'PNG', 'right_index__'] as $secret) {
            $this->assertStringNotContainsString($secret, $dump);
        }
    }

    public function test_values_are_not_logged_stored_or_shown_to_employers(): void
    {
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02');

        $this->assertStringNotContainsString('987.6', json_encode(session()->all()).implode($this->logged).AuditLog::get()->toJson().BiometricEnrolment::sole()->toJson());

        $employer = $this->makeUser('employer');
        $this->realCheck(['employer_id' => (string) $employer->getKey(), 'status' => 'confirmed', 'decided_at' => now()]);
        foreach (['/employer/identity-checks', '/employer/identity-checks/IDC-ABCDEFGHIJ'] as $url) {
            $this->actingAs($employer)->get($url)->assertOk()
                ->assertDontSee('threshold')->assertDontSee('987.6')->assertDontSee('distance 0')->assertDontSee('identity-demo');
        }
    }

    #[DataProvider('otherRoles')]
    public function test_other_roles_are_refused(string $role): void
    {
        $user = $role === 'student' ? $this->student : $this->makeUser($role, ['email' => 'other@example.test']);

        $this->actingAs($user)->get('/identity-demo')->assertForbidden();
        $this->actingAs($user)->get('/identity-demo/image/fingerprint/demo-001/right_index/01')->assertForbidden();
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02', [], $user)->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', 'biometric.demo_run')->count());
    }

    public static function otherRoles(): array
    {
        return [['student'], ['employer'], ['admin'], ['police_verifier'], ['referee']];
    }

    public function test_guests_are_sent_to_login(): void
    {
        auth()->logout();

        $this->get('/identity-demo')->assertRedirect('/login');
    }

    public function test_outside_simulation_mode_there_are_no_controls_and_nothing_runs(): void
    {
        config(['academiq.biometric.capture_mode' => 'hardware']);

        $this->actingAs($this->desk)->get('/identity-demo')->assertOk()->assertSee('works only in simulation mode')
            ->assertDontSee('Run comparison')->assertDontSee('Quick scenarios')->assertDontSee('<select', false);
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertForbidden();
        $this->actingAs($this->desk)->get('/identity-demo/image/fingerprint/demo-001/right_index/01')->assertForbidden();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/compare'));
    }

    public function test_hardware_enrolments_are_never_compared_in_the_demo(): void
    {
        BiometricEnrolment::sole()->update(['simulated' => false]);

        $this->actingAs($this->desk)->get('/identity-demo')->assertSee('No enrolled student yet');
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertNotFound();
    }

    public static function badInput(): array
    {
        return [
            'person walks up' => [['fp_person' => '../..'], 'fp_person'],
            'person with slash' => [['iris_person' => 'demo-001/../demo-002'], 'iris_person'],
            'finger sample path' => [['slots' => ['finger' => ['sample' => 'right_index|../../secret'], 'eye' => ['sample' => 'left|02']]], 'slots.finger.sample'],
            'eye position path' => [['slots' => ['finger' => ['sample' => 'right_index|02'], 'eye' => ['sample' => '../..|secret']]], 'slots.eye.sample'],
            'student operator' => [['student' => ['$ne' => 'x']], 'student'],
        ];
    }

    #[DataProvider('badInput')]
    public function test_path_traversal_and_malformed_choices_are_rejected(array $override, string $field): void
    {
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02', $override)->assertSessionHasErrors($field);
        $this->assertSame(0, AuditLog::where('action', 'biometric.demo_run')->count());
    }

    public function test_uploads_are_refused(): void
    {
        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02', ['slots' => [
            'finger' => ['sample' => 'right_index|02', 'upload' => \Illuminate\Http\UploadedFile::fake()->image('x.png')],
            'eye' => ['sample' => 'left|02'],
        ]])->assertSessionHasErrors('slots.finger.upload');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/compare'));
    }

    public function test_thumbnails_come_only_from_inside_the_dataset(): void
    {
        $this->actingAs($this->desk)->get('/identity-demo/image/fingerprint/demo-001/right_index/01')->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'no-store, private');
        foreach ([
            '/identity-demo/image/fingerprint/..%2F../right_index/01',
            '/identity-demo/image/fingerprint/%2E%2E/right_index/01',
            '/identity-demo/image/fingerprint/demo-001/right_index/..%2F..%2Fsecret',
            '/identity-demo/image/fingerprint/demo-001/nose/01',
            '/identity-demo/image/fingerprint/demo-001/right_index/99',
            '/identity-demo/image/face/demo-001/right_index/01',
        ] as $url) {
            $this->actingAs($this->desk)->get($url)->assertNotFound();
        }
    }

    public function test_loading_thumbnails_does_not_use_up_the_run_limit(): void
    {
        foreach (range(1, 30) as $_) {
            $this->actingAs($this->desk)->get('/identity-demo/image/fingerprint/demo-001/right_index/01')->assertOk();
        }

        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertOk();
    }

    public function test_runs_are_throttled(): void
    {
        foreach (range(1, 20) as $_) {
            $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertOk();
        }

        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertStatus(429);
    }

    public function test_a_finger_that_was_not_enrolled_is_not_compared(): void
    {
        file_put_contents($this->tmp.'/fingerprint/demo-001/right_thumb__01.png', $this->png(50));

        $this->run_demo('demo-001', 'right_thumb|01', 'demo-001', 'left|02')->assertOk()->assertSee('NOT CHECKED')->assertSee('was not enrolled');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/compare'));
    }

    public function test_service_outage_is_not_checked_and_audited(): void
    {
        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->run_demo('demo-001', 'right_index|02', 'demo-001', 'left|02')->assertOk()
            ->assertSee('NOT CHECKED')->assertSee('Nothing was compared')->assertDontSee('Original owner confirmed');
        $this->assertSame('service_unavailable', AuditLog::where('action', 'biometric.demo_run')->sole()->event_metadata['reason']);
    }

    public static function scenarios(): array
    {
        return [
            'genuine' => ['genuine', 'demo-001', 'right_index|02', 'left|02', 'MATCH'],
            'impostor' => ['impostor', 'demo-002', 'right_index|01', 'left|01', 'NO MATCH'],
            'poor' => ['poor', 'demo-001', 'right_index|poor-blur', 'left|poor-blur', 'RETRY'],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_quick_scenario_prefills_and_reports_the_expectation(string $key, string $person, string $finger, string $eye, string $expected): void
    {
        $page = $this->actingAs($this->desk)->get('/identity-demo?scenario='.$key)->assertOk();
        $page->assertSee('value="'.$finger.'" selected', false)->assertSee('value="'.$eye.'" selected', false);

        $this->run_demo($person, $finger, $person, $eye, ['scenario' => $key])->assertOk()
            ->assertSee("expected $expected, got $expected.")->assertSee('behaved as expected');
    }

    public function test_scenario_verdict_is_dropped_when_the_pickers_were_changed(): void
    {
        $this->run_demo('demo-002', 'right_index|01', 'demo-002', 'left|01', ['scenario' => 'genuine'])
            ->assertSee('NO MATCH')->assertDontSee('behaved as expected')->assertDontSee('NOT the expected');
    }

    public function test_scenarios_explain_what_is_missing_without_a_suitable_enrolment(): void
    {
        BiometricEnrolment::sole()->update(['dataset_sources' => []]);

        $this->actingAs($this->desk)->get('/identity-demo?scenario=genuine')->assertOk()
            ->assertSee('This scenario needs a student enrolled')->assertSee('No dataset image recorded');
    }
}
