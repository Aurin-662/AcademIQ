<?php

namespace Tests\Feature;

use App\Models\BiometricEnrolment;
use App\Models\IdentityCheck;
use App\Models\StudentReference;
use App\Models\VerificationToken;
use App\Services\Credentials\IssuerService;
use Tests\TestCase;

class BiometricLiveTest extends TestCase
{
    public function test_fingerprint_and_iris_with_the_real_engines(): void
    {
        if (! env('BIOMETRIC_LIVE_TEST')) {
            $this->markTestSkipped('Set BIOMETRIC_LIVE_TEST=1 to run against the real biometric-service.');
        }
        $this->assertDirectoryExists(storage_path('simulation/iris/demo-002'), 'Run scripts/prepare_simulation_data.py demo first.');
        $this->withoutVite();
        config(['academiq.biometric.simulation_path' => storage_path('simulation'),
            'academiq.biometric.capture_mode' => 'simulation',
            'academiq.biometric.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'academiq.issuer_key_path' => sys_get_temp_dir().'/live-keys']);
        $issuer = $this->makeUser('issuer');
        app(IssuerService::class)->authorize($issuer, 'Live', 'Registrar');
        $student = $this->makeUser('student');
        $employer = $this->makeUser('employer');
        $desk = $this->makeUser('desk_operator');
        $admin = $this->makeUser('admin');
        StudentReference::create(['student_reference' => 'LIVE-1', 'user_id' => (string) $student->getKey(), 'account_status' => 'active']);
        VerificationToken::create(['token_id' => 'ACQ-LIVE-LIVE-LIVE-LIVE', 'student_reference' => 'LIVE-1', 'status' => 'active', 'expires_at' => now()->addDay(), 'claims' => []]);

        $this->actingAs($issuer)->post('/issuer/biometrics/LIVE-1', ['fp_person' => 'demo-001', 'iris_person' => 'demo-001', 'consent' => '1', 'slots' => [
            'finger1' => ['sample' => 'right_index|01'], 'finger2' => ['sample' => 'left_index|01'],
            'eye_left' => ['sample' => 'left|01'], 'eye_right' => ['sample' => 'right|01']]])->assertSessionHasNoErrors();
        $this->assertCount(4, BiometricEnrolment::sole()->positions);

        $new = function () use ($employer) {
            IdentityCheck::query()->delete();
            $this->actingAs($employer)->post('/employer/identity-checks', ['token_id' => 'ACQ-LIVE-LIVE-LIVE-LIVE'])->assertSessionHasNoErrors();

            return IdentityCheck::sole();
        };
        $wrong = [];
        $try = function (IdentityCheck $c, string $label, array $finger, array $eye, string $expected) use ($desk, &$wrong) {
            $this->actingAs($desk)->post('/desk/checks/'.$c->check_id, ['fp_person' => $finger[0], 'iris_person' => $eye[0],
                'slots' => ['finger' => ['sample' => $finger[1]], 'eye' => ['sample' => $eye[1]]]])->assertSessionHasNoErrors();
            $got = session('identity_result')['outcome'];
            if ($got !== $expected) {
                $wrong[] = "$label: expected $expected, got $got. ".session('identity_result')['message'];
            }
        };
        [$g, $i] = ['demo-001', 'demo-002'];

        $try($new(), 'genuine: right finger 02 + left eye 02', [$g, 'right_index|02'], [$g, 'left|02'], 'MATCH');
        $try($new(), 'genuine: left finger 02 + right eye 02', [$g, 'left_index|02'], [$g, 'right|02'], 'MATCH');
        $try($new(), 'genuine: same images as enrolment', [$g, 'right_index|01'], [$g, 'left|01'], 'MATCH');

        $c = $new();
        $try($c, 'impostor: other finger + other eye', [$i, 'right_index|01'], [$i, 'left|01'], 'NO MATCH');
        $try($c, 'mixed: genuine finger + impostor eye', [$g, 'right_index|02'], [$i, 'left|01'], 'NO MATCH');
        $try($c, 'mixed: impostor finger + genuine eye', [$i, 'right_index|01'], [$g, 'left|02'], 'NO MATCH');
        $this->assertSame('locked', $c->refresh()->status);
        $try($c, 'locked request refuses a genuine capture', [$g, 'right_index|02'], [$g, 'left|02'], 'NOT CHECKED');
        $this->actingAs($admin)->post('/admin/identity-checks/'.$c->check_id, ['action' => 'unlock', 'note' => 'live'])->assertSessionHasNoErrors();
        $try($c, 'poor finger (blur)', [$g, 'right_index|poor-blur'], [$g, 'left|02'], 'RETRY');
        $try($c, 'poor finger (partial)', [$g, 'right_index|poor-partial'], [$g, 'left|02'], 'RETRY');
        $try($c, 'poor eye (blur)', [$g, 'right_index|02'], [$g, 'left|poor-blur'], 'RETRY');
        $try($c, 'poor eye (partial)', [$g, 'right_index|02'], [$g, 'left|poor-partial'], 'RETRY');
        $this->assertSame(0, $c->refresh()->attempts);
        $try($c, 'impostor on the other pair', [$i, 'left_index|01'], [$i, 'right|01'], 'NO MATCH');
        $try($c, 'genuine after reopening', [$g, 'right_index|02'], [$g, 'left|02'], 'MATCH');

        $this->assertSame([], $wrong);

        $before = $c->refresh()->getAttributes();
        foreach ([
            'genuine' => [$g, 'right_index|02', 'left|02', 'Original owner confirmed'],
            'impostor' => [$i, 'right_index|01', 'left|01', 'Not the credential owner'],
            'poor' => [$g, 'right_index|poor-blur', 'left|poor-blur', 'Retake the capture'],
        ] as $scenario => [$person, $finger, $eye, $sentence]) {
            $this->actingAs($desk)->get('/identity-demo?scenario='.$scenario)->assertOk()->assertSee('value="'.$finger.'" selected', false);
            $this->actingAs($desk)->post('/identity-demo', ['student' => 'LIVE-1', 'scenario' => $scenario, 'fp_person' => $person, 'iris_person' => $person,
                'slots' => ['finger' => ['sample' => $finger], 'eye' => ['sample' => $eye]]])
                ->assertOk()->assertSee($sentence)->assertSee('The system behaved as expected.');
        }
        $this->assertEquals($before, $c->refresh()->getAttributes());
    }
}
