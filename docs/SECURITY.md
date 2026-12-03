# Security and privacy

## Privacy boundary (enforced in code and tests)

1. Private credential data (values, issuer signature, salt) exists only on the holder side. The server builds it at issuance, seals it to the student's wallet public key (ECIES, P-256) and keeps only ciphertext until the wallet acknowledges receipt, then deletes it.
2. The wallet stores packages in IndexedDB encrypted with AES-GCM under a key derived from the student's passphrase (PBKDF2-SHA256, 600k iterations). There is no plaintext copy in localStorage. Each account has its own wallet database.
3. Proof generation runs in the browser. The backend receives only the Groth16 proof and its public signals (6 for a single claim, 27 for a token or a request with several criteria). A request carrying private-data fields is refused (422).
4. D1 stores commitments, status and metadata, never credential contents. Proofs are verified in memory and discarded; `proof_results` and `proof_submissions` hold only outcome metadata.
5. Employers receive an outcomes-only PDF. Participant remarks and police references are never shown to employers. Results of checks the applicant declined are never included.
6. Consent is validated (owner, decision, scope, expiry, not revoked) before any academic proof is accepted or background task is created. Withdrawing consent cancels outstanding work.
7. Every report download is audited; reports sit on a private disk (no public URL), are served only to the owning employer, and are hash-checked before serving.

## Keys (do not confuse them)

- **Issuer signing key** (EdDSA over BabyJubJub): authenticates credentials. Private half is stored encrypted with `APP_KEY` on disk (`ISSUER_KEY_PATH`), never in MongoDB, never in browser code. Public half is in `authorized_issuers`. Rotation: Admin > Issuers > Rotate key; the old key is retired, credentials it signed keep verifying until re-issued or revoked.
- **If an earlier build ran with a relative `ISSUER_KEY_PATH`**, issuer keys may have been written under `public/storage/`, inside the web root. Remove that folder, and if the server was reachable by others, rotate those issuer keys. Relative paths are now resolved from the project root.
- **Groth16 verification key**: verifies proofs. Stored in `verification_keys` per circuit version. Retire a version in Admin > Verification keys to reject proofs made under it.

## Controls

CSRF on all forms; password hashing (bcrypt); login throttling (5 attempts per email+IP) and route rate limits; session regeneration on login; no account enumeration on password reset; role middleware plus scoped queries (another user's resource is 404); mass assignment guarded for `role`/`is_active`; NoSQL operator injection blocked by validating inputs as strings (tested); output escaping via Blade; security headers (CSP, X-Frame-Options DENY, nosniff, Referrer-Policy, Permissions-Policy, HSTS on HTTPS); append-only audit log (model refuses update/delete); atomic compare-and-set on single-use states (consent decision, proof submission, background response, update/revoke).

## Accounts and passwords

- Account passwords need at least 6 characters (`academiq.password_min`), at the owner's request. This is **below the 8 that NIST SP 800-63B asks for**. Sign-in is limited to 5 failed attempts per email and address per 5 minutes; raise the minimum before any real deployment. The wallet passphrase is separate and still needs 12.
- Every signed-in user can change their password. An administrator can set a temporary one. Accounts created by staff, and reset accounts, must choose a new password at the next sign-in. A change or reset ends the user's other sessions at their next request and cancels outstanding reset links.
- Emailed reset links need a real mail server (`MAIL_MAILER`, `MAIL_HOST` and the rest). With the default `log` mailer the link is only written to `storage/logs`, and the "Forgot password" page says so.
- **Self-registration does not prove identity.** A student must use `surname + roll @stud.kuet.ac.bd`, but nothing checks that they own that mailbox, so someone could register another student's roll first. Such accounts are marked "Self-registered, not confirmed" on the Students page and in the issue form. Issuing is not blocked: staff must check before they issue or enrol biometrics. Email confirmation is needed before real use.

## Wallet unlock and forgotten passphrase

- The passphrase is asked **once per sign-in**. After unlocking, the browser keeps the two wallet keys in IndexedDB as non-extractable `CryptoKey` objects, tied to a random per-sign-in marker. They are dropped on Sign out, on Lock, when any page is opened without that sign-in, and after the session lifetime without activity.
- **Trade-off.** Non-extractable keys cannot be read out, but a script running on this site, or someone using the unlocked browser profile, can use them while they are stored. If the browser is closed without signing out, they stay on disk until the next page load drops them or they expire. On a shared computer, students must sign out.
- A forgotten passphrase cannot be recovered. The student starts a new wallet, which needs the **account password**. The server then discards undelivered packages, marks active credentials "Re-issue requested", and notifies staff and the student. Staff enter the values again, because the server does not keep them.
- Someone who knows the account password can replace the wallet key and would receive re-issued credentials. **Staff must confirm who is asking before they re-issue.**

## Requests with several criteria

- One request can ask for a minimum CGPA, a passing year range, department, degree and university together. It is proven with the `claimset` circuit, bound to the request id. The circuits are unchanged.
- The employer learns, **for each criterion, whether it is met**. A single-claim request can only succeed or not be proven; here a "not met" result is also sent. The wallet warns the student before sending one.
- CGPA can only be checked at 2.00, 2.50, 3.00, 3.25, 3.50, 3.75 and 4.00. The server sees which of these levels the student passes while it verifies, and stores only the result of the requested criteria. No proof or public signals are stored.

## Known limitations and residual risks

- CSP allows `'unsafe-eval'` (Alpine.js standard build) and `script-src-attr 'unsafe-inline'` (confirm dialogs). Moving to the Alpine CSP build and removing inline handlers would tighten this.
- The trusted setup is a single-party development ceremony. A compromised setup could allow forged proofs. Use a multi-party ceremony for production.
- If a student loses both wallet passphrase and backup, credentials cannot be recovered; KUET must re-issue. This is by design.
- Whoever holds `APP_KEY` plus the key directory can sign credentials. Protect both, restrict filesystem access, and consider an HSM or KMS-backed signer for production.
- A student who has a package can prove claims until the credential is revoked or superseded; revocation is enforced at verification time by the server.
- MongoDB uniqueness (emails, ids, one proof per request) is enforced by the index migration, which is not run automatically. Run it before production; until then the app-level checks still apply.
- Background results are only as trustworthy as the portal users KUET provisions.
- Audit-log append-only is enforced at the application layer. For stronger guarantees use a database role with insert-only rights on `audit_logs`.

Please report vulnerabilities privately to the KUET system owners.

## Dependency audit (checked 2026-12-01)

- **`composer audit`: 5 advisories in 3 transitive packages**, published 2026-11-25 and **not yet fixed here**: `symfony/http-kernel` (CVE-2026-133743), `symfony/mailer` (CVE-2026-133751, CVE-2026-133755) and `symfony/routing` (CVE-2026-133746, CVE-2026-133754). Update them (`composer update "symfony/*" --with-dependencies`), run all tests, and review the advisories before any deployment.
- **`npm audit --omit=dev`: 18 findings (12 low, 2 moderate, 4 high)**, the high ones in `ws`, `bfj`, `jsonpath` and `underscore`, all under `snarkjs`/`circomlibjs`. AcademiQ calls only `snarkjs.groth16.fullProve` and `groth16.verify`, which do not use those code paths. Update regularly and re-run `npm run test:zkp` after upgrades.
- **Matching service (Python and Java): not audited.**

## Desk identity check (fingerprint and iris)

An employer asks for a check on a token, a desk operator captures one finger and one eye, and both are compared 1:1 with the templates enrolled for that student. **This build has no scanner and runs in simulation mode.**

### What a "confirmed" result proves

With real, supervised, certified scanners and measured thresholds it would show that the finger **and** the eye presented at the desk match the ones **enrolled under this student account**. Both must pass.

### What it does not prove

- **Simulation mode proves nothing about a real person.** Images come from a dataset or an upload that the desk operator chooses. Anyone who can pick the enrolled images can produce MATCH. Such results are stored and shown as `simulated`.
- **No liveness detection.** A photograph, print, screen replay, moulded finger or a stolen image file is treated like a live capture.
- **No proof that the enrolled biometrics belong to the named student.** Enrolment records the student's consent as ticked by the issuer. It does **not** check an identity document (the NID check was removed at the owner's request). An issuer, or someone using an issuer's account, can enrol another person under a student's name, and that person will then be "confirmed". A real deployment needs a witnessed, documented identity check at enrolment.
- **Accuracy is not measured.** The thresholds (`academiq.biometric.match`: fingerprint similarity at least 40, iris distance at most 0.35) are provisional starting values. The evaluation has only been run on the demo images, with 2 genuine trials per modality, which says nothing about error rates.
- **The fingerprint quality gate is a home-made heuristic** (`biometric-service/app/fp_quality.py`), not NIST NFIQ 2, calibrated on three sample prints.
- **Not a certified product.** Neither the engines nor this system has been evaluated or certified here for identity verification. open-iris is built for near-infrared iris images; other sensors are untested.

### A real deployment needs, at minimum

1. Supervised, certified fingerprint and iris scanners with presentation-attack (liveness) detection, behind a real `CaptureSource` (`HardwareBridgeSource` is an unimplemented stub). Uploads must be disabled.
2. Identity-document verification and a witness at enrolment.
3. Thresholds chosen from `scripts/biometric_eval.py` results on a large, representative, lawfully obtained dataset from the same scanners, with an agreed false accept target.
4. A validated quality measure (for example NFIQ 2 for fingerprints).
5. A legal and data protection review covering biometric data, consent, retention, deletion requests, and a non-biometric alternative for people who decline or cannot enrol.
6. A security review, including the items under "Residual risks".

### Privacy

- **Biometric data cannot be changed.** A leaked password can be reset; a leaked fingerprint or iris cannot. Treat templates as being as sensitive as images: research has shown that look-alike images can be reconstructed from templates.
- **What is stored.** Templates only, never images, in their own collection (`biometric_templates`), encrypted with AES-256-GCM under `BIOMETRIC_KEY`, which must differ from `APP_KEY`. The student id is sealed inside the ciphertext, so a record copied to another student does not open. `identity_checks` holds outcomes only.
- **Images** are processed in memory. The service writes none to disk or logs. PHP writes uploads to temporary files, so the development Compose file mounts the app's `/tmp` in memory (`tmpfs`). Production must do the same. Memory can still be swapped to disk: disable or encrypt swap and core dumps.
- **Scores** are used for the decision and discarded. The application does not log or store them. Desk and employer pages never show them, and a desk NO MATCH does not say which modality failed. The evaluation script writes totals only. The one exception is the identity match demo, below.
- **Identity match demo** (`/identity-demo`, roles `issuer` and `desk_operator`) shows each modality's result, value and threshold, for demonstration. It works only in simulation mode, only on enrolments made in simulation mode, and only with dataset images (no uploads, so no one can tune an image against a visible score). It writes nothing to identity checks. Each run is audited as `biometric.demo_run` with the operator, the enrolled student reference, the dataset files presented and the outcome. It does not ask the student first or notify them, and it shows dataset images to those two roles. **Do not enable simulation mode where real people are enrolled; remove or disable this page before any real deployment.**
- Enrolment also records which dataset file each template came from (person and sample name, never the image). It is deleted with the templates.
- **Who sees what.** Employer: confirmed or not confirmed, method, time, simulated flag. Desk operator: student name and reference, requesting company, outcome. Student: their stored positions and dates, and checks about them. Admin: locked requests with attempt outcomes and review notes. No screen shows a template.
- **Consent.** An issuer must tick that the student consented; `consent_at` is recorded. The student is not asked electronically. The student is notified of enrolment and of every check request.
- **Deletion.** A student can delete their templates at any time, which removes the record immediately; checks then return NOT CHECKED. Deletion does **not** remove: audit entries (student reference, finger and eye positions), `identity_checks` records (student id and reference, company, outcomes, review notes), notifications (and any email already sent), database backups, or data MongoDB has not yet overwritten on disk. Decide how long those are kept and how backups are purged.
- **Retention.** Templates expire `BIOMETRIC_RETENTION_DAYS` after enrolment (default 1825) and are removed by `academiq:purge-biometrics`, which runs daily **only if the scheduler is running**. Expired templates are refused at the desk even before the purge. Identity check records and audit entries have no automatic retention limit.
- **Datasets** in `storage/simulation/` are images of real research subjects. Follow each dataset's terms, never commit them, and do not put real students' images there or upload them in simulation mode.

### Controls

- Only an issuer with active authorization enrols. Only a `desk_operator` (provisioned by an admin) runs checks. Only admins review locked requests, and they cannot mark identity confirmed.
- Three failed comparisons lock a request. Poor-quality captures and service outages do not count. One attempt per request runs at a time.
- Enrolments, rejections, attempts, locks, reviews, deletions and purges are audited (`biometric.*`), without images, templates or scores.
- `biometric-service` sits on an `internal` Docker network with no published port, requires a shared secret of 32 or more characters, runs as a non-root user with a read-only filesystem and dropped capabilities, and runs offline with the iris model baked in.

### Keys and model

- `BIOMETRIC_KEY`: whoever holds it and the database can read every template. Store it apart from database backups and back it up separately; losing it means enrolling everyone again. There is no key rotation tool.
- `BIOMETRIC_SHARED_SECRET`: changing it means restarting the app and the service.
- Iris segmentation model `iris_semseg_upp_scse_mobilenetv2.onnx`, HuggingFace `Worldcoin/iris-semantic-segmentation`, snapshot `e6c8fbb8e2e7e024a58818530a6e3ae5c005f47a`, SHA-256 `1228a1c760791749fceeedf9322e24f098aac80234368e1beee156e1e8fa57e7`. The build prints the hash but does not enforce it: compare it after every rebuild.

### Residual risks

- A compromised application server can read templates (it holds the key) and can query the matcher repeatedly. The service returns raw scores to its caller, which permits score-guided attacks. The three-attempt limit applies to the web flow, not to the service.
- The attempt limit is per request. After a request is confirmed or closed, the employer can open a new one with three fresh attempts, and staff can reopen a locked one.
- Traffic between app and service is plain HTTP on the internal network. Use TLS if they run on different hosts.
- The compare endpoints parse templates supplied by the caller; the parsers have not been hardened.
- `open-iris` pins old releases of its dependencies. The service image has **not** had a vulnerability audit; run one (for example `pip-audit`) and review the Java dependencies before real use.
- With `APP_DEBUG=true`, framework error pages expose request details. It must be `false` outside development.

### Measuring accuracy

```sh
mkdir -p storage/app/private/biometric-eval
docker compose run --rm \
  -v "$PWD/storage/simulation:/data:ro" -v "$PWD/scripts:/scripts:ro" \
  -v "$PWD/storage/app/private/biometric-eval:/out" \
  biometric-service python /scripts/biometric_eval.py /data --out /out/eval.csv
```

In PowerShell, write it on one line without the backslashes. In Git Bash on Windows, put `MSYS_NO_PATHCONV=1` before it. On Linux, add `--user "$(id -u)"` after `run`. The CSV gives false accept and false reject rates, with 95 % upper bounds, at several thresholds for fingerprint, iris and the AND rule, plus how many images the quality gates rejected. `--help` explains how trials are counted. Do not choose thresholds from the demo images or from a few hundred comparisons. AND rows built from separate fingerprint and iris datasets use virtual people and assume the two modalities are independent.
