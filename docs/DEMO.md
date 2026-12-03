# Demo walkthrough (fictional data)

Reset and seed (local only; `--fresh` wipes ALL data in the dev database, issuer keys and stored reports):

```sh
docker compose run --rm app php artisan academiq:demo --fresh --force
docker compose run --rm app php artisan zkp:register credential 1   # academiq:demo registers both circuits
docker compose run --rm app php artisan zkp:register claimset 1
```

Every demo account uses the password `demo-password-123`.

| Role | Email |
|---|---|
| Admin and authorized issuer | admin@demo.academiq.test |
| Issuer | issuer@demo.academiq.test |
| Employer | employer@demo.academiq.test |
| Police verifier (demo, not official) | police@demo.academiq.test |
| Referee | referee@demo.academiq.test |
| Previous employer | previous@demo.academiq.test |
| Students (refs `KUET-DEMO-001`, `KUET-DEMO-002`) | student1@demo.academiq.test, student2@demo.academiq.test |

## Steps (this exact flow was run end to end in a real browser)

1. **Student wallet.** Sign in as student1, open Wallet, choose a passphrase (12+ characters) and create the wallet. The browser generates the delivery key; the passphrase never leaves the device. Sign out.
2. **Issue.** Sign in as admin, Credentials > Issue credential: student reference `KUET-DEMO-001`, CGPA `3.52`, any programme/degree. Sign out.
3. **Receive.** Sign in as student1, open Wallet, unlock. The credential package is decrypted and stored locally (encrypted). The server keeps only commitment and status.
4. **Request.** Sign in as employer, New request: applicant `KUET-DEMO-001`, academic claim "CGPA at least 3.00", tick Police verification (give a lawful basis) and Reference check (position). Submit.
5. **Consent.** As student1 the Dashboard shows the request. Review exactly what each check shares, approve (untick items to decline them).
6. **Prove.** From the request page choose Generate proof, unlock, press Generate. The proof is built in the browser; only the proof and six public values are sent. Result: TRUE.
7. **Background.** Sign in as police: open the task, choose Clear, submit. Sign in as referee: choose Recommend, submit.
8. **Report.** As employer open the request: status Completed, report ready. Download the PDF (the download is logged and shown in the access history). The PDF contains outcomes only.
9. **Audit.** As admin, Audit log: filter group `report`, `proof`, `consent`. Request log shows scope and consent.

Rejection checks to try: withdraw consent before proving; revoke the credential (Admin > Credentials) before proving (result FALSE); submit a second proof for the same request (rejected).

## Accounts

- **Staff create a student:** as admin or issuer, Students > New student account (name, 7-digit roll, department, email, initial password). The student changes the password at the first sign-in.
- **A student registers:** Create account > Student. The email must be the last name plus the roll, for example "Bipro Biswas", roll 2207096: `biswas2207096@stud.kuet.ac.bd`. Staff then press **Confirm** on the Students page once they have checked the person.
- **Passwords** need at least 6 characters. "Password" in the top bar changes your own; as admin, Users > Reset password sets a temporary one for someone else.
- **Authorize an issuer:** create a user with the role "Authorized Issuer", then Issuers > choose the account. This gives it the signing key it needs to issue credentials and enrol biometrics.

## Wallet

- The passphrase is asked once after sign-in. "Sign out" or "Lock" closes the wallet.
- A student sets up the wallet first; only then can KUET issue to that roll. A new credential arrives when the student opens the dashboard or wallet.
- **Forgot the passphrase:** Wallet > "Forgot your passphrase?" > new passphrase and the account password. As admin or issuer, open the credential marked "Re-issue requested", check the person, then "Issue new version".

## Request with several criteria

As employer: New request > "Several criteria together", fill in the ones you need. The student approves it and generates the proof; the employer sees each criterion as verified or not met.

## "Issuer signing key unavailable"

The issuer's record is in the database but its key file cannot be read from `storage/app/issuer-keys`. This happens when the project folder is replaced or moved to another computer without that folder, when `APP_KEY` changes, or after running a version before the key path fix with a relative `ISSUER_KEY_PATH` (it could write keys under `public/storage/`).

Fix: sign in as admin, open Issuers, and press **Rotate key** for the issuer marked "Key file missing". Issue again. If a `public/storage/app/issuer-keys` folder exists, delete it: private keys must never be inside the web folder.

## Verify a report

Open `/verify-report` and enter the report ID and authenticity code printed on the PDF.

## Desk identity check (fingerprint and iris, simulated)

Prepare once:

```sh
sh biometric-spike/fetch-samples.sh
python scripts/prepare_simulation_data.py demo
docker compose up -d mongo app biometric-service
docker compose run --rm app php artisan academiq:demo
```

`.env` needs `BIOMETRIC_SHARED_SECRET` and `BIOMETRIC_KEY` (see `.env.example`).
All demo accounts use the password shown by `academiq:demo`.

1. **Issuer** (`issuer@demo.academiq.test`): Biometric enrolment, choose a student, load `demo-001`
   for both dataset people, pick the `01` image in each of the four boxes, tick consent, enrol.
2. **Token.** The student (after steps 1 to 3 of the walkthrough above, so a credential is in the
   wallet): Verification tokens > New, unlock the wallet, tick CGPA, Generate token. Copy the token.
   Then the **employer** (`employer@demo.academiq.test`): Verify a token, open it, and choose
   **Request identity check**.
3. **Desk operator** (`desk@demo.academiq.test`): open the request and load a dataset person.
   - `demo-001`, `02` images: **MATCH**.
   - `demo-002`: **NO MATCH**. Three of these lock the request.
   - Genuine finger with a `demo-002` eye, or the reverse: **NO MATCH**, because both must pass.
   - A `poor-*` image: **RETRY**, with no attempt used.
4. **Admin**: Identity reviews, reopen or close a locked request.
5. **Employer**: Identity checks shows only confirmed or not, method, time and the simulated flag.
6. **Student**: Biometric templates lists the checks, and can delete the templates.

### Identity match demo (one page, for showing a supervisor)

Needs only the accounts, the demonstration images and one enrolment (step 1 above, `demo-001`
`01` images in all four boxes). Run `npm run build` once if the page looks unstyled
(`docker compose run --rm app npm run build`).

Sign in as the **desk operator** or **issuer** and open **Identity match demo**. The left side shows
what was enrolled at KUET, the right side what is presented at the company.

| Quick scenario | Presented | Expected |
|---|---|---|
| Genuine (demo-001 02) | The same person, another image | **MATCH**: original owner confirmed |
| Impostor (demo-002) | Another person | **NO MATCH**: not the credential owner |
| Poor quality | `poor-blur` images | **RETRY**: retake the capture |

Press a scenario, then **Run comparison**. The result shows each modality with its value and
threshold, the overall result (both must match) and whether it was the expected one. You can also
pick any dataset image yourself. Demo runs use no attempt and change no real identity check.
They appear in the audit log as `biometric.demo_run`.
