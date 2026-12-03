<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BiometricEnrolment;
use App\Models\StudentReference;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Biometrics\BiometricUnavailable;
use App\Services\Biometrics\TemplateVault;
use App\Services\Credentials\IssuerService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BiometricEnrolmentTest extends TestCase
{
    private const REF = 'KUET-BIO-001';

    private string $tmp;

    private User $issuer;

    private User $student;

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->tmp = sys_get_temp_dir().'/bio-enrol-'.Str::random(8);
        foreach (['fingerprint/sim-001/right_index__01.png', 'fingerprint/sim-001/left_index__01.png',
            'fingerprint/sim-001/right_index__poor-blur.png', 'iris/sim-001/left__01.png', 'iris/sim-001/right__01.png'] as $i => $file) {
            File::ensureDirectoryExists(dirname($this->tmp.'/'.$file));
            file_put_contents($this->tmp.'/'.$file, $this->png($i));
        }
        config([
            'academiq.biometric.simulation_path' => $this->tmp,
            'academiq.biometric.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'academiq.biometric.service_secret' => str_repeat('s', 40),
            'academiq.issuer_key_path' => $this->tmp.'/issuer-keys',
        ]);

        $this->issuer = $this->makeUser('issuer');
        app(IssuerService::class)->authorize($this->issuer, 'Test Issuer', 'Registrar');
        $this->student = $this->makeUser('student', ['name' => 'Bio Student']);
        StudentReference::create(['student_reference' => self::REF, 'user_id' => (string) $this->student->getKey(),
            'account_status' => 'active', 'wallet_public_key' => null]);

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
        imagefill($img, 0, 0, imagecolorallocate($img, $shade * 20, $shade * 20, $shade * 20));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function fakeService(int $quality = 90, int $irisStatus = 200): void
    {
        $n = 0;
        Http::fake(function (Request $request) use (&$n, $quality, $irisStatus) {
            $n++;
            if (str_contains($request->url(), '/fp/template')) {
                return Http::response(['template' => base64_encode("FPTEMPLATEMARKER-$n"), 'quality' => $quality]);
            }

            return $irisStatus === 200
                ? Http::response(['template' => ['iris_codes' => "IRISMARKER-$n", 'mask_codes' => "MASKMARKER-$n", 'iris_code_version' => 'v']])
                : Http::response(['error' => 'extraction_failed'], $irisStatus);
        });
    }

    private function form(array $override = []): array
    {
        return array_replace_recursive([
            'fp_person' => 'sim-001', 'iris_person' => 'sim-001', 'consent' => '1',
            'slots' => [
                'finger1' => ['sample' => 'right_index|01'], 'finger2' => ['sample' => 'left_index|01'],
                'eye_left' => ['sample' => 'left|01'], 'eye_right' => ['sample' => 'right|01'],
            ],
        ], $override);
    }

    private function enrol(array $form = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->issuer)->from('/issuer/biometrics/'.self::REF)
            ->post('/issuer/biometrics/'.self::REF, $this->form($form));
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(0, BiometricEnrolment::count());
    }

    private function lastAudit(string $action): ?AuditLog
    {
        return AuditLog::where('action', $action)->orderByDesc('timestamp')->first();
    }

    public function test_only_an_issuer_reaches_enrolment(): void
    {
        $this->get('/issuer/biometrics')->assertRedirect('/login');
        foreach (['admin', 'student', 'employer', 'referee'] as $role) {
            $user = $role === 'student' ? $this->student : $this->makeUser($role);
            $this->actingAs($user)->get('/issuer/biometrics')->assertForbidden();
            $this->actingAs($user)->post('/issuer/biometrics/'.self::REF, $this->form())->assertForbidden();
        }
        $this->assertNothingSaved();
    }

    public function test_issuer_without_active_authorization_cannot_enrol(): void
    {
        Http::fake();
        $other = $this->makeUser('issuer', ['email' => 'unauthorised@example.test']);

        $this->actingAs($other)->get('/issuer/biometrics/'.self::REF)->assertForbidden();
        $this->enrol(as: $other)->assertForbidden();

        $this->assertNothingSaved();
        Http::assertNothingSent();
    }

    public function test_pages_show_the_banner_and_the_dataset_choices(): void
    {
        $this->actingAs($this->issuer)->get('/issuer/biometrics')->assertOk()
            ->assertSee('SIMULATION MODE - images come from a dataset, not a scanner')->assertSee(self::REF)->assertSee('Not enrolled');

        $this->actingAs($this->issuer)->get('/issuer/biometrics/'.self::REF.'?fp_person=sim-001&iris_person=sim-001')->assertOk()
            ->assertSee('SIMULATION MODE')->assertSee('right index · 01')->assertSee('poor-blur (poor quality)')
            ->assertSee('Student consented')->assertDontSee('NID');

        $this->actingAs($this->issuer)->get('/issuer/biometrics/NO-SUCH-REF')->assertNotFound();
    }

    public function test_enrolment_stores_encrypted_templates_and_no_images(): void
    {
        $this->fakeService();

        $this->enrol()->assertRedirect('/issuer/biometrics')->assertSessionHas('status');

        $record = BiometricEnrolment::sole();
        $studentId = (string) $this->student->getKey();
        $this->assertSame($studentId, $record->student_id);
        $this->assertSame(['fingerprint:right_index', 'fingerprint:left_index', 'iris:left', 'iris:right'], $record->positions);
        $this->assertTrue($record->simulated);
        $this->assertNotNull($record->consent_at);
        $this->assertNotNull($record->enrolled_at);
        $this->assertEqualsWithDelta(1825, $record->enrolled_at->diffInDays($record->expires_at), 0.01);
        $this->assertArrayNotHasKey('payload', $record->toArray());

        $documents = DB::connection('mongodb')->getDatabase()->selectCollection('biometric_templates')->find()->toArray();
        $this->assertCount(1, $documents);
        $this->assertSame('bio-'.$studentId, $documents[0]['_id']);
        $raw = json_encode($documents);
        $this->assertStringContainsString($record->payload, $raw);
        foreach (['MARKER', base64_encode('FPTEMPLATEMARKER'), base64_encode($this->png(0)), 'PNG'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw);
        }

        $templates = app(TemplateVault::class)->open($studentId, $record->payload);
        $this->assertCount(4, $templates);
        $this->assertSame(base64_encode('FPTEMPLATEMARKER-1'), $templates[0]['template']);
        $this->assertSame('IRISMARKER-3', $templates[2]['template']['iris_codes']);

        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/iris/template?eye=right')
            && $r->hasHeader('X-Biometric-Secret', str_repeat('s', 40)));
        $this->assertSame(['fingerprint:right_index', 'fingerprint:left_index', 'iris:left', 'iris:right'], $this->lastAudit('biometric.enrolled')->event_metadata['positions']);
        $this->assertSame(1, UserNotification::where('user_id', $studentId)->where('type', 'biometric.enrolled')->count());
    }

    public function test_uploaded_images_work_and_the_same_image_twice_is_refused(): void
    {
        $this->fakeService();
        $upload = fn (int $shade) => UploadedFile::fake()->createWithContent("capture$shade.png", $this->png($shade));
        $slots = fn (int $second) => ['slots' => [
            'finger1' => ['position' => 'right_thumb', 'upload' => $upload(10)],
            'finger2' => ['position' => 'left_thumb', 'upload' => $upload($second)],
        ]];

        $this->enrol($slots(10))->assertSessionHasErrors('enrolment');
        $this->assertNothingSaved();

        $this->enrol($slots(11))->assertSessionHasNoErrors();
        $this->assertContains('fingerprint:right_thumb', BiometricEnrolment::sole()->positions);
    }

    public function test_student_consent_is_required(): void
    {
        Http::fake();
        $this->enrol(['consent' => '0'])->assertSessionHasErrors('enrolment');

        $this->assertNothingSaved();
        Http::assertNothingSent();
        $this->assertSame('no_consent', $this->lastAudit('biometric.enrolment_rejected')->event_metadata['reason']);
    }

    public function test_two_different_fingers_and_both_eyes_are_required(): void
    {
        Http::fake();
        $this->enrol(['slots' => ['finger2' => ['sample' => 'right_index|poor-blur']]])->assertSessionHasErrors('enrolment');
        $this->enrol(['slots' => ['eye_right' => ['sample' => 'left|01']]])->assertSessionHasErrors('slots.eye_right');
        $this->enrol(['slots' => ['finger1' => ['sample' => '']]])->assertSessionHasErrors('slots.finger1');
        $this->enrol(['slots' => ['finger1' => ['sample' => 'nose|01']]])->assertSessionHasErrors('slots.finger1');
        $this->assertNothingSaved();
        Http::assertNothingSent();
    }

    public function test_poor_fingerprint_quality_is_rejected_and_nothing_is_saved(): void
    {
        $this->fakeService(quality: config('academiq.biometric.min_fingerprint_quality') - 1);

        $this->enrol()->assertSessionHasErrors(['slots.finger1', 'slots.finger2', 'enrolment'])->assertSessionDoesntHaveErrors('slots.eye_left');

        $this->assertNothingSaved();
        $meta = $this->lastAudit('biometric.enrolment_rejected')->event_metadata;
        $this->assertSame('poor_quality', $meta['reason']);
        $this->assertSame(['fingerprint:right_index', 'fingerprint:left_index'], $meta['positions']);
        $this->assertArrayNotHasKey('quality', $meta);
    }

    public function test_quality_at_the_threshold_is_accepted(): void
    {
        $this->fakeService(quality: config('academiq.biometric.min_fingerprint_quality'));
        $this->enrol()->assertSessionHasNoErrors();
        $this->assertSame(1, BiometricEnrolment::count());
    }

    public function test_unusable_iris_image_is_rejected(): void
    {
        $this->fakeService(irisStatus: 422);

        $this->enrol()->assertSessionHasErrors(['slots.eye_left', 'slots.eye_right'])->assertSessionDoesntHaveErrors('slots.finger1');
        $this->assertNothingSaved();
    }

    public function test_service_down_means_not_checked_and_nothing_saved(): void
    {
        foreach ([
            fn () => throw new ConnectionException('Connection refused'),
            fn () => Http::response(['error' => 'engine_unavailable'], 503),
            fn () => Http::response(['error' => 'unauthorised'], 401),
            fn () => Http::response(['unexpected' => true]),
        ] as $behaviour) {
            Http::swap(new Factory);
            Http::fake($behaviour);

            $this->enrol()->assertSessionHasErrors('enrolment');
            $this->assertStringContainsString('NOT CHECKED', session('errors')->first('enrolment'));
        }
        $this->assertNothingSaved();
        $this->assertSame('service_unavailable', $this->lastAudit('biometric.enrolment_rejected')->event_metadata['reason']);
        $this->actingAs($this->issuer)->get('/admin/students')->assertOk();
        $this->actingAs($this->student)->get('/student')->assertOk();
    }

    public function test_missing_or_shared_encryption_key_blocks_enrolment(): void
    {
        Http::fake();
        foreach ([null, 'too-short', config('app.key')] as $key) {
            config(['academiq.biometric.key' => $key]);
            $this->enrol()->assertSessionHasErrors('enrolment');
        }
        $this->assertNothingSaved();
        Http::assertNothingSent();
    }

    public function test_hardware_mode_reports_that_capture_is_not_implemented(): void
    {
        Http::fake();
        config(['academiq.biometric.capture_mode' => 'hardware']);

        $this->actingAs($this->issuer)->get('/issuer/biometrics/'.self::REF)->assertOk()->assertDontSee('SIMULATION MODE');
        $this->enrol(['slots' => ['finger1' => ['position' => 'right_index'], 'finger2' => ['position' => 'left_index']]])
            ->assertSessionHasErrors('slots.finger1');

        $this->assertStringContainsString('not implemented', session('errors')->first('slots.finger1'));
        $this->assertNothingSaved();
        Http::assertNothingSent();
    }

    public function test_a_second_enrolment_cannot_replace_the_first(): void
    {
        $this->fakeService();
        $this->enrol()->assertSessionHasNoErrors();
        $payload = BiometricEnrolment::sole()->payload;

        $this->enrol()->assertSessionHasErrors('enrolment');

        $this->assertSame($payload, BiometricEnrolment::sole()->payload);
        $this->actingAs($this->issuer)->get('/issuer/biometrics/'.self::REF)->assertSee('must first delete');
    }

    public function test_database_refuses_a_duplicate_that_slips_past_the_check(): void
    {
        $this->fakeService();
        BiometricEnrolment::create(['id' => BiometricEnrolment::idFor((string) $this->student->getKey()), 'student_id' => 'racing-writer']);

        $this->enrol()->assertSessionHasErrors('enrolment');

        $this->assertSame(1, BiometricEnrolment::count());
        $this->assertSame('already_enrolled', $this->lastAudit('biometric.enrolment_rejected')->event_metadata['reason']);
    }

    public function test_stored_templates_do_not_open_for_another_student_or_key(): void
    {
        $vault = app(TemplateVault::class);
        $sealed = $vault->seal('student-a', [['modality' => 'iris', 'position' => 'left', 'template' => 'x']]);
        $this->assertCount(1, $vault->open('student-a', $sealed));

        foreach ([fn () => $vault->open('student-b', $sealed),
            function () use ($vault, $sealed) {
                config(['academiq.biometric.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
                $vault->open('student-a', $sealed);
            }] as $attempt) {
            try {
                $attempt();
                $this->fail('Templates should not open.');
            } catch (BiometricUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_student_sees_what_is_stored_but_never_the_templates(): void
    {
        $this->fakeService();
        $this->enrol();

        $page = $this->actingAs($this->student)->get('/student/biometrics')->assertOk()
            ->assertSee('SIMULATION MODE')->assertSee('right index')->assertSee('Simulated')->assertSee('Delete my templates');

        $this->assertStringNotContainsString('MARKER', $page->getContent());
        $this->assertStringNotContainsString(BiometricEnrolment::sole()->payload, $page->getContent());
    }

    public function test_student_deletes_only_their_own_templates(): void
    {
        $this->fakeService();
        $this->enrol();
        $other = $this->makeUser('student', ['email' => 'other@example.test']);

        $this->actingAs($other)->delete('/student/biometrics')->assertRedirect();
        $this->assertSame(1, BiometricEnrolment::count());
        $this->actingAs($this->issuer)->delete('/student/biometrics')->assertForbidden();

        $this->actingAs($this->student)->delete('/student/biometrics')->assertRedirect('/student/biometrics')->assertSessionHas('status');

        $this->assertNothingSaved();
        $this->assertSame(1, AuditLog::where('action', 'biometric.deleted')->count());
        $this->actingAs($this->student)->get('/student/biometrics')->assertSee('No biometric templates are stored');
        $this->enrol()->assertSessionHasNoErrors();
    }

    public function test_retention_purge_deletes_only_expired_enrolments(): void
    {
        $this->fakeService();
        $this->enrol();

        $this->artisan('academiq:purge-biometrics')->assertSuccessful();
        $this->assertSame(1, BiometricEnrolment::count());

        $this->travel(config('academiq.biometric.retention_days') + 1)->days();
        $this->artisan('academiq:purge-biometrics')->assertSuccessful();

        $this->assertNothingSaved();
        $this->assertSame(1, AuditLog::where('action', 'biometric.purged')->count());
        $this->assertSame(1, UserNotification::where('type', 'biometric.purged')->count());
    }

    public function test_no_images_or_templates_reach_logs_audit_entries_or_responses(): void
    {
        $this->fakeService();
        $ok = $this->enrol();
        BiometricEnrolment::query()->delete();
        Http::swap(new Factory);
        Http::fake(fn () => Http::response('IRISMARKER-leak internal error', 500));
        $failed = $this->enrol();

        $everything = implode("\n", $this->logged)
            .json_encode(AuditLog::all()->toArray())
            .json_encode(UserNotification::all()->toArray())
            .json_encode(session()->all())
            .$ok->getContent().$failed->getContent();

        foreach (['MARKER', base64_encode('FPTEMPLATEMARKER'), base64_encode($this->png(0)), "\x89PNG"] as $needle) {
            $this->assertStringNotContainsString($needle, $everything);
        }
    }
}
