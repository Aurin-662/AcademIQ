<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\AuthorizedIssuer;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use App\Services\Accounts\StudentAccounts;
use App\Services\Credentials\BulkImport;
use App\Services\Credentials\IssuerService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function registration(array $change = []): array
    {
        return $change + ['role' => 'student', 'name' => 'Bipro Biswas', 'email' => 'biswas2207096@stud.kuet.ac.bd',
            'student_reference' => '2207096', 'department' => 1, 'password' => 'six123', 'password_confirmation' => 'six123'];
    }

    private function newStudent(array $change = []): array
    {
        return $change + ['name' => 'Aurin Farzana', 'email' => 'farzana2207107@stud.kuet.ac.bd', 'student_reference' => '2207107', 'department' => 1, 'password' => 'start1'];
    }

    public function test_all_requested_departments_exist_and_old_numbers_keep_their_meaning(): void
    {
        $this->assertEqualsCanonicalizing(['CE', 'URP', 'BECM', 'ARCH', 'EEE', 'CSE', 'ECE', 'BME', 'MSE', 'ME', 'IEM'], array_values(config('academiq.department_codes')));
        $this->assertSame(array_keys(config('academiq.programmes')), array_keys(config('academiq.department_codes')));
        $this->assertSame('Computer Science & Engineering', config('academiq.programmes')[1]);
        $this->assertSame('Civil Engineering', config('academiq.programmes')[4]);
        foreach (config('academiq.department_codes') as $code => $short) {
            $this->assertSame($code, BulkImport::resolve('programmes', $short), $short);
            $this->assertSame($code, BulkImport::resolve('programmes', strtolower($short)), $short);
            $this->assertSame($code, BulkImport::resolve('programmes', config('academiq.programmes')[$code]), $short);
        }
        $this->assertSame(5, BulkImport::resolve('programmes', 'IPE'));
        $this->assertSame(5, BulkImport::resolve('programmes', 'Industrial & Production Engineering'));
        $this->get('/register')->assertOk()->assertSee('BECM - Building Engineering', false)->assertSee('URP - Urban', false);
    }

    public function test_student_registers_with_the_kuet_address_and_a_six_character_password(): void
    {
        $this->post('/register', $this->registration(['email' => 'Biswas2207096@STUD.kuet.ac.bd']))->assertRedirect(route('student.dashboard'));

        $user = User::where('email', 'biswas2207096@stud.kuet.ac.bd')->sole();
        $record = StudentReference::where('student_reference', '2207096')->sole();
        $this->assertSame((string) $user->getKey(), $record->user_id);
        $this->assertTrue($record->isUnconfirmed());
        $this->assertFalse((bool) $user->must_change_password);
        $this->assertSame('Computer Science & Engineering', StudentProfile::where('student_reference', '2207096')->value('department'));
        $this->get('/student/wallet')->assertOk();
    }

    public static function wrongAddresses(): array
    {
        return [
            'other domain' => [['email' => 'biswas2207096@gmail.com']],
            'look-alike domain' => [['email' => 'biswas2207096@stud.kuet.ac.bd.example.com']],
            'first name' => [['email' => 'bipro2207096@stud.kuet.ac.bd']],
            'another roll' => [['email' => 'biswas2207095@stud.kuet.ac.bd']],
            'extra characters' => [['email' => 'biswas2207096x@stud.kuet.ac.bd']],
            'non-latin name' => [['name' => 'বিপ্র বিশ্বাস']],
        ];
    }

    #[DataProvider('wrongAddresses')]
    public function test_student_registration_refuses_any_other_address(array $change): void
    {
        $this->post('/register', $this->registration($change))->assertSessionHasErrors('email');
        $this->assertSame(0, User::count());
        $this->assertSame(0, StudentReference::count());
    }

    public function test_address_uses_the_last_name_without_punctuation(): void
    {
        $this->assertSame('biswas2207096@stud.kuet.ac.bd', StudentAccounts::kuetEmail('  Bipro   Biswas ', '2207096'));
        $this->assertSame('uddin2201001@stud.kuet.ac.bd', StudentAccounts::kuetEmail('Md. Rahim Uddin', '2201001'));
        $this->assertSame('obrien2201002@stud.kuet.ac.bd', StudentAccounts::kuetEmail("Sam O'Brien", '2201002'));
        $this->assertNull(StudentAccounts::kuetEmail('1234', '2201002'));
    }

    public static function badFields(): array
    {
        return [
            'no roll' => [['student_reference' => ''], 'student_reference'],
            'short roll' => [['student_reference' => '12345'], 'student_reference'],
            'roll with letters' => [['student_reference' => '22O7096'], 'student_reference'],
            'no department' => [['department' => ''], 'department'],
            'unknown department' => [['department' => 99], 'department'],
            'no name' => [['name' => ''], 'name'],
            'five characters' => [['password' => 'five5', 'password_confirmation' => 'five5'], 'password'],
        ];
    }

    #[DataProvider('badFields')]
    public function test_student_registration_requires_every_field(array $change, string $field): void
    {
        $this->post('/register', $this->registration($change))->assertSessionHasErrors($field);
        $this->assertSame(0, User::count());
    }

    public function test_a_roll_can_have_only_one_account_and_employers_cannot_take_student_addresses(): void
    {
        $this->post('/register', $this->registration())->assertSessionHasNoErrors();
        auth()->logout();
        $this->post('/register', $this->registration(['name' => 'Other Das', 'email' => 'das2207096@stud.kuet.ac.bd']))->assertSessionHasErrors('student_reference');
        $this->post('/register', ['role' => 'employer', 'company_name' => 'X', 'name' => 'X', 'email' => 'farzana2207107@stud.kuet.ac.bd', 'password' => 'six123', 'password_confirmation' => 'six123'])->assertSessionHasErrors('email');
        $this->assertSame(1, User::count());
    }

    #[DataProvider('staff')]
    public function test_staff_create_a_student_who_must_choose_their_own_password(string $role): void
    {
        $staff = $this->makeUser($role);
        $this->actingAs($staff)->post('/admin/students', $this->newStudent())->assertSessionHasNoErrors();

        $student = User::where('email', 'farzana2207107@stud.kuet.ac.bd')->sole();
        $this->assertSame('student', $student->role);
        $this->assertTrue($student->must_change_password);
        $this->assertFalse(StudentReference::where('student_reference', '2207107')->sole()->isUnconfirmed());
        $this->assertSame(1, AuditLog::where('action', 'admin.student_created')->count());
        $this->actingAs($staff)->get('/admin/students')->assertOk()->assertSee('2207107')->assertSee('Aurin Farzana')->assertSee('Computer Science');
        $this->actingAs($staff)->post('/admin/students', $this->newStudent(['email' => 'second@example.test']))->assertSessionHasErrors('student_reference');

        auth()->logout();
        $this->post('/login', ['email' => $student->email, 'password' => 'start1']);
        $this->get('/student')->assertRedirect(route('account.password'));
        $this->get('/student/wallet')->assertRedirect(route('account.password'));
        $this->get('/account/password')->assertOk()->assertSee('set by KUET staff');
        $this->post('/account/password', ['current_password' => 'start1', 'password' => 'mine12', 'password_confirmation' => 'mine12'])->assertSessionHasNoErrors();
        $this->get('/student')->assertOk();
    }

    public static function staff(): array
    {
        return [['admin'], ['issuer']];
    }

    public function test_other_roles_cannot_create_students(): void
    {
        foreach (['student', 'employer', 'desk_operator'] as $role) {
            $this->actingAs($this->makeUser($role, ['email' => "$role@example.test"]))->post('/admin/students', $this->newStudent())->assertForbidden();
        }
        $this->assertSame(0, StudentReference::count());
    }

    public function test_admin_user_form_creates_a_complete_student_and_old_incomplete_ones_can_be_repaired(): void
    {
        $admin = $this->makeUser('admin');
        $base = ['name' => 'Aurin Farzana', 'email' => 'farzana2207107@stud.kuet.ac.bd', 'role' => 'student', 'password' => 'start1'];
        $this->actingAs($admin)->post('/admin/users', $base)->assertSessionHasErrors(['student_reference', 'department']);
        $this->actingAs($admin)->post('/admin/users', $base + ['student_reference' => '2207107', 'department' => 7])->assertSessionHasNoErrors();
        $this->assertSame('Urban & Regional Planning', StudentProfile::where('student_reference', '2207107')->value('department'));

        $orphan = $this->makeUser('student', ['name' => 'Old Account', 'email' => 'old@example.test']);
        $this->actingAs($admin)->get('/admin/students')->assertSee('Accounts without a roll')->assertSee('old@example.test');
        $this->actingAs($admin)->post('/admin/students/'.$orphan->getKey().'/record', ['student_reference' => '2207001', 'department' => 2])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get('/admin/students')->assertDontSee('Accounts without a roll');
        $this->actingAs($orphan->fresh())->get('/student/wallet')->assertOk();
        $this->actingAs($admin)->post('/admin/students/'.$orphan->getKey().'/record', ['student_reference' => '2207002', 'department' => 2])->assertNotFound();
    }

    public function test_staff_confirm_a_self_registered_roll(): void
    {
        $this->post('/register', $this->registration());
        auth()->logout();
        $issuer = $this->makeUser('issuer');

        $this->actingAs($issuer)->getJson('/admin/students/2207096/lookup')->assertJson(['found' => true, 'unconfirmed' => true, 'programme_code' => 1]);
        $this->actingAs($issuer)->get('/admin/students')->assertSee('Self-registered, not confirmed');
        $this->actingAs($issuer)->post('/admin/students/2207096/confirm')->assertSessionHasNoErrors();
        $this->assertFalse(StudentReference::where('student_reference', '2207096')->sole()->isUnconfirmed());
        $this->actingAs($issuer)->post('/admin/students/2207096/confirm')->assertStatus(422);
        $this->assertSame(1, AuditLog::where('action', 'admin.student_confirmed')->count());
    }

    #[DataProvider('everyRole')]
    public function test_every_role_can_change_its_password(string $role): void
    {
        $user = $this->makeUser($role);
        $this->actingAs($user)->get('/account/password')->assertOk()->assertSee('Change password');
        $this->actingAs($user)->post('/account/password', ['current_password' => 'wrong-one', 'password' => 'abc123', 'password_confirmation' => 'abc123'])->assertSessionHasErrors('current_password');
        $this->actingAs($user)->post('/account/password', ['current_password' => 'correct-horse-battery', 'password' => 'abc12', 'password_confirmation' => 'abc12'])->assertSessionHasErrors('password');
        $this->actingAs($user)->post('/account/password', ['current_password' => 'correct-horse-battery', 'password' => 'abc123', 'password_confirmation' => 'abc124'])->assertSessionHasErrors('password');
        $this->actingAs($user)->post('/account/password', ['current_password' => 'correct-horse-battery', 'password' => 'abc123', 'password_confirmation' => 'abc123'])
            ->assertRedirect($user->roleEnum()->home())->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('abc123', $user->fresh()->password));
        $this->assertSame(1, AuditLog::where('action', 'auth.password_changed')->count());
    }

    public static function everyRole(): array
    {
        return [['admin'], ['issuer'], ['student'], ['employer'], ['previous_employer'], ['referee'], ['police_verifier'], ['desk_operator']];
    }

    public function test_admin_resets_a_password_and_the_user_must_replace_it(): void
    {
        $admin = $this->makeUser('admin');
        $user = $this->makeUser('employer');
        $token = Password::createToken($user);

        $this->actingAs($admin)->post('/admin/users/'.$user->getKey().'/password', ['password' => 'abc'])->assertSessionHasErrorsIn('reset', 'password');
        $this->actingAs($admin)->post('/admin/users/'.$user->getKey().'/password', ['password' => 'temp12'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('temp12', $user->fresh()->password));
        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertFalse(Password::tokenExists($user, $token));
        $this->assertStringNotContainsString('temp12', AuditLog::get()->toJson());
        $this->actingAs($admin)->post('/admin/users/'.$admin->getKey().'/password', ['password' => 'temp12'])->assertStatus(422);
        $this->actingAs($this->makeUser('issuer'))->post('/admin/users/'.$user->getKey().'/password', ['password' => 'temp12'])->assertForbidden();
    }

    public function test_a_session_opened_before_a_password_change_is_ended(): void
    {
        $user = $this->makeUser('student');
        RateLimiter::clear('login:student@example.test|127.0.0.1');
        $this->post('/login', ['email' => $user->email, 'password' => 'correct-horse-battery']);
        $this->get('/account/password')->assertOk();

        $user->fresh()->forceFill(['password' => 'changed-elsewhere'])->save();
        $this->app['auth']->forgetGuards();

        $this->get('/account/password')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_emailed_reset_accepts_six_characters_and_says_when_mail_is_not_set_up(): void
    {
        $user = $this->makeUser('student');
        $this->get('/forgot-password')->assertSee('does not send email yet');
        config(['mail.default' => 'smtp']);
        $this->get('/forgot-password')->assertDontSee('does not send email yet');

        $user->forceFill(['must_change_password' => true])->save();
        $this->post('/reset-password', ['token' => Password::createToken($user), 'email' => $user->email, 'password' => 'six123', 'password_confirmation' => 'six123'])->assertRedirect(route('login'));
        $this->assertFalse($user->fresh()->must_change_password);
    }

    public function test_signing_in_does_not_use_up_the_password_reset_limit(): void
    {
        foreach (range(1, 12) as $i) {
            $this->post('/login', ['email' => "nobody$i@example.test", 'password' => 'whatever']);
        }

        $this->post('/forgot-password', ['email' => 'nobody@example.test'])->assertSessionHas('status');
        $this->post('/verify-report', ['report_id' => 'x', 'code' => 'y'])->assertStatus(302);
    }

    public function test_authorize_issuer_offers_only_accounts_that_are_not_yet_authorized(): void
    {
        config(['academiq.issuer_key_path' => sys_get_temp_dir().'/acc-keys-'.uniqid()]);
        $admin = $this->makeUser('admin', ['name' => 'Head Admin']);
        $done = $this->makeUser('issuer', ['name' => 'Done Issuer', 'email' => 'done@example.test']);
        app(IssuerService::class)->authorize($done, 'Done', 'Registrar');

        $this->actingAs($admin)->get('/admin/issuers')->assertSee('What this is for')->assertSee('Head Admin (admin@example.test)')->assertDontSee('(done@example.test)');
        app(IssuerService::class)->authorize($admin, 'Head', 'Registrar');
        $this->actingAs($admin)->get('/admin/issuers')->assertSee('already authorized');
        $this->assertSame(2, AuthorizedIssuer::count());
    }
}
