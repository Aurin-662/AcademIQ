<?php

namespace Tests\Feature;

use App\Models\AuthorizedIssuer;
use App\Models\Credential;
use App\Models\StudentProfile;
use App\Models\StudentReference;
use App\Models\User;
use App\Services\Credentials\CredentialService;
use App\Services\Credentials\IssuerKeyStore;
use App\Services\Credentials\IssuerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class IssuerKeyTest extends TestCase
{
    private User $admin;
    private AuthorizedIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['academiq.issuer_key_path' => storage_path('app/issuer-keys-test')]);
        $this->admin = $this->makeUser('admin');
        $this->issuer = app(IssuerService::class)->authorize($this->admin, 'Dr. Test', 'Controller');
        foreach (['2207086', '2207096'] as $i => $roll) {
            $u = $this->makeUser('student', ['email' => "s$i@example.test"]);
            $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
            $ec = openssl_pkey_get_details($key)['ec'];
            StudentProfile::create(['user_id' => (string) $u->getKey(), 'student_reference' => $roll]);
            StudentReference::create(['student_reference' => $roll, 'user_id' => (string) $u->getKey(), 'account_status' => 'active',
                'wallet_public_key' => base64_encode("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))]);
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob(storage_path('app/issuer-keys-test/*.key')) ?: []);
        parent::tearDown();
    }

    private function keyFile(): string
    {
        return storage_path('app/issuer-keys-test/'.$this->issuer->fresh()->current_key_id.'.key');
    }

    private function single(array $o = []): array
    {
        return $o + ['student_reference' => '2207086', 'cgpa' => '3.46', 'institution_code' => 1, 'programme_code' => 1, 'degree_category' => 1, 'passing_year' => 2026, 'issue_date' => '2026-06-01'];
    }

    private function preview(): string
    {
        $csv = \App\Services\Credentials\BulkImport::template();
        $lines = preg_split('/\r?\n/', trim($csv));
        $columns = str_getcsv($lines[0], ',', '"', '');
        $rows = [$lines[0]];
        foreach (['2207086', '2207096'] as $roll) {
            $values = ['student_id' => $roll, 'name' => 'Student', 'institution' => 'KUET', 'degree' => 'BSc', 'department' => 'CSE', 'cgpa' => '3.46', 'passing_year' => '2025'];
            $row = str_getcsv($lines[1], ',', '"', '');
            foreach ($columns as $i => $c) {
                $row[$i] = $values[$c] ?? $row[$i];
            }
            $rows[] = implode(',', array_map(fn ($v) => '"'.$v.'"', $row));
        }
        $file = UploadedFile::fake()->createWithContent('batch.csv', implode("\n", $rows)."\n");
        $page = $this->actingAs($this->admin)->post('/admin/import/preview', ['file' => $file])->assertOk();
        preg_match('/name="import_id" value="([^"]+)"/', $page->getContent(), $m);

        return $m[1];
    }

    public function test_missing_key_file_gives_a_message_instead_of_a_server_error_for_single_issue(): void
    {
        unlink($this->keyFile());
        $this->actingAs($this->admin)->get('/admin/credentials/new')->assertOk()->assertSee('cannot be read on this server');
        $this->actingAs($this->admin)->from('/admin/credentials/new')->post('/admin/credentials', $this->single())
            ->assertRedirect('/admin/credentials/new')->assertSessionHasErrors('credential');
        $this->assertSame(0, Credential::count());
    }

    public function test_missing_key_file_gives_a_message_for_bulk_issue_and_keeps_the_staged_file(): void
    {
        $id = $this->preview();
        $file = $this->keyFile();
        $saved = file_get_contents($file);
        unlink($file);
        $this->actingAs($this->admin)->post('/admin/import/commit', ['import_id' => $id])->assertRedirect('/admin/import')->assertSessionHasErrors('file');
        $this->actingAs($this->admin)->get('/admin/import')->assertOk()->assertSee('cannot be read on this server');
        $this->assertSame(0, Credential::count());

        file_put_contents($file, $saved);
        $this->actingAs($this->admin)->post('/admin/import/commit', ['import_id' => $id])->assertSessionHasNoErrors();
        $this->assertSame(2, Credential::count());
    }

    public function test_repeated_or_expired_import_returns_to_the_upload_page(): void
    {
        $this->actingAs($this->admin)->post('/admin/import/commit', ['import_id' => '0e1165dd-8f92-4a97-aae1-8a5a4f2d71e2'])
            ->assertRedirect('/admin/import')->assertSessionHasErrors('file');
    }

    public function test_key_encrypted_with_another_app_key_counts_as_unreadable(): void
    {
        file_put_contents($this->keyFile(), (new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('abc'));
        $this->assertFalse(app(IssuerKeyStore::class)->available($this->issuer->current_key_id));
        $this->actingAs($this->admin)->post('/admin/credentials', $this->single())->assertSessionHasErrors('credential');
        file_put_contents($this->keyFile(), Crypt::encryptString('00'));
        $this->assertTrue(app(IssuerKeyStore::class)->available($this->issuer->current_key_id));
    }

    public function test_rotating_the_key_repairs_single_and_bulk_issue(): void
    {
        $old = app(CredentialService::class)->issue($this->admin, $this->single());
        unlink($this->keyFile());
        $this->actingAs($this->admin)->get('/admin/issuers')->assertOk()->assertSee('Key file missing');
        $this->actingAs($this->admin)->post("/admin/issuers/{$this->issuer->getKey()}/rotate")->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/admin/issuers')->assertDontSee('Key file missing');

        $this->actingAs($this->admin)->post('/admin/credentials', $this->single(['student_reference' => '2207096']))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/import/commit', ['import_id' => $this->preview()])->assertSessionHasNoErrors();
        $this->assertGreaterThanOrEqual(3, Credential::count());

        $this->assertSame('active', $old->fresh()->credential_status);
        $this->assertSame('retired', collect($this->issuer->fresh()->keys)->firstWhere('key_id', $old->issuer_key_id)['status']);
    }

    public function test_demo_setup_replaces_an_unreadable_demo_key(): void
    {
        $this->artisan('academiq:demo')->assertSuccessful();
        $demo = AuthorizedIssuer::where('name', 'Demo Registrar (DEMO)')->firstOrFail();
        unlink(storage_path('app/issuer-keys-test/'.$demo->current_key_id.'.key'));
        $this->artisan('academiq:demo')->expectsOutputToContain('a new one was created')->assertSuccessful();
        $this->assertTrue(app(IssuerKeyStore::class)->available($demo->fresh()->current_key_id));
    }
}
