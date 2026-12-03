# AcademiQ

**Trust Academic Credentials. Verify Without Revealing.**
Academic credential verification for KUET: students hold signed credentials in a private browser wallet and prove selected claims to employers with Zero-Knowledge Proofs, with consent-based background checks.

Stack: Laravel 13 (PHP 8.3), MongoDB 7 (replica set) via `mongodb/laravel-mongodb`, Blade + Tailwind 4 + Alpine.js + Vite, Circom 2 + SnarkJS (Groth16), dompdf. Development runs in Docker.

## Quick start

Prerequisites: Docker Desktop (Compose v2).

```sh
cd academiq
cp .env.example .env
docker compose build
docker compose run --rm app composer install
docker compose run --rm app npm ci
docker compose run --rm app php artisan key:generate
```

Set the two biometric values in `.env`. Each command prints one value to paste:

```sh
docker compose run --rm app php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"                  # BIOMETRIC_SHARED_SECRET=
docker compose run --rm app php -r "echo 'base64:'.base64_encode(random_bytes(32)), PHP_EOL;"  # BIOMETRIC_KEY=
```

Then:

```sh
docker compose run --rm app npm run build
docker compose run --rm app php artisan zkp:register credential 1
docker compose run --rm app php artisan zkp:register claimset 1    # verification tokens
docker compose run --rm app php artisan academiq:demo              # fictional demo accounts (local only)
docker compose up -d mongo app biometric-service
```

App: http://localhost:8000. Demo walkthrough: [docs/DEMO.md](docs/DEMO.md).

For live reloading during development, also start `vite`. It writes `public/hot` while it runs. If
pages load without styles after Vite has stopped, delete that file.

First real admin (instead of demo data): `docker compose run --rm app php artisan academiq:make-admin you@kuet.example "Your Name"`, then authorize that admin as an issuer under Admin > Issuers.

Scheduler (expires stale requests/tasks, deletes expired biometric templates): `docker compose run --rm app php artisan schedule:work`.

## Tests

```sh
docker compose run --rm app php artisan test      # 163 tests + 1 opt-in live test; database `academiq_test` (wiped per test; refuses non-*_test DBs)
docker compose run --rm app npm run test:zkp      # 12 circuit tests
sh biometric-spike/fetch-samples.sh               # sample images for the next two
docker compose run --rm -v "$PWD/biometric-spike/samples:/samples:ro" biometric-service python -m pytest -q -p no:cacheprovider tests   # 32 matching service tests
python -m unittest discover -s scripts/tests      # 26 script tests (host Python 3.9+, Pillow)
# Whole identity check with the real engines:
python scripts/prepare_simulation_data.py demo
docker compose run --rm -e BIOMETRIC_LIVE_TEST=1 app php artisan test --filter=BiometricLiveTest
```

Some tests write report PDFs into `storage/app/private/reports`.

## Environment variables

| Variable | Purpose |
|---|---|
| `APP_KEY` | Laravel key. **Also encrypts issuer signing keys.** Losing it loses signing ability. |
| `MONGODB_URI`, `MONGODB_DATABASE` | MongoDB connection. A replica set is required (transactions). |
| `ISSUER_KEY_PATH` | Directory of encrypted issuer private keys (default `storage/app/issuer-keys`). Back up with `APP_KEY`. |
| `NODE_BIN` | Node binary for signing and proof verification (Node 20+). |
| `BIOMETRIC_SHARED_SECRET` | Secret (32+ chars) between the app and `biometric-service`. |
| `BIOMETRIC_KEY` | 32-byte key (`base64:...`) that encrypts stored biometric templates. Must differ from `APP_KEY`; losing it means re-enrolling. |
| `BIOMETRIC_CAPTURE_MODE` | `simulation` (default, dataset images, see `storage/simulation/README.md`) or `hardware` (not implemented). |
| `BIOMETRIC_RETENTION_DAYS` | Days before stored templates are deleted by the daily `academiq:purge-biometrics` job (default 1825). |
| `MAIL_*` | Email notifications. Only sent when `MAIL_MAILER` is a real mailer; otherwise in-app only and `emailed_at` stays empty. |
| `SESSION_SECURE_COOKIE`, `SESSION_ENCRYPT`, `APP_DEBUG`, `APP_ENV` | Production hardening, see [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md). |

## Architecture (modular monolith)

```
app/Http/Controllers/{Admin,Student,Employer,External,Auth}   thin controllers
app/Services/Credentials   1.x issue/update/revoke, signing keys, field encoding
app/Services/ZKP           2.x proof intake + Groth16 verification
app/Services/Verification  3.x gateway (request, consent, routing) + collector
app/Services/BackgroundChecks  4.x police / referee / previous employer
app/Services/Reports       5.x PDF report + authenticity
app/Services/AuditLogger   append-only audit log
app/Services/Biometrics    desk identity check: capture, enrolment, template encryption, decision
biometric-service/         SourceAFIS + open-iris matching (internal Docker network only)
zkp/                       circuit, build script, verification keys, Node helpers
resources/js/wallet.js     holder-side encrypted wallet + in-browser prover
```

Logical stores. **D1 (credentials):** `credentials`, `credential_versions`, `authorized_issuers`, `verification_keys`, `student_references`, `credential_deliveries` (ciphertext only, deleted on receipt). **D2 (verification):** `verification_requests`, `consent_records`, `proof_submissions`, `proof_results`, `background_verifications`, `police_verifications`, `referee_responses`, `employment_verifications`, `verification_reports`, `audit_logs`. Identity check: `biometric_templates` (encrypted), `identity_checks`. Platform: `users`, `student_profiles`, `employer_profiles`, `notifications`, `contact_messages`.

## Desk identity check (fingerprint and iris)

An employer asks for a check on a token, a desk operator captures one finger and one eye, and both
must match the student's own enrolled templates. There is no scanner: images come from a dataset
(simulation mode), so a result proves nothing about a real person. Walkthrough:
[docs/DEMO.md](docs/DEMO.md).

## Roles

`admin`, `issuer`, `student`, `employer`, `previous_employer`, `referee`, `police_verifier`, `desk_operator`. Only students and employers can self-register; every other account is provisioned by an admin.

## Documentation

- [docs/DEMO.md](docs/DEMO.md): repeatable end-to-end demo
- [docs/SECURITY.md](docs/SECURITY.md): privacy boundary, threat notes, known limitations
- [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md): production checklist
- [zkp/README.md](zkp/README.md): circuit, claims, setup, key rotation

## Honest limitations

- The trusted setup built by `zkp/build.sh` is a **single-party development ceremony**. Run a multi-party ceremony before production.
- Police, referee and employment checks are **manual responses** typed by authorized portal users. There is no integration with any police, government or KUET system, and the UI says so.
- The KUET logo is a replaceable placeholder; supply authorized branding files.
- MongoDB indexes/uniqueness live in `database/migrations/2026_01_01_000000_create_indexes.php`. Migrations are never run automatically; run `php artisan migrate` deliberately.
- Email verification at registration is not implemented.
