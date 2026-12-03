<x-layouts.app title="Credential wallet">
<div x-data="wallet({{ \Illuminate\Support\Js::from(\App\Services\Accounts\WalletSession::config($ref)) }})">
    <p x-show="err" x-cloak class="mb-4 rounded-lg border border-bad/30 bg-bad/10 p-3 text-sm text-bad" role="alert" x-text="err"></p>
    <p x-show="msg" x-cloak class="mb-4 rounded-lg border border-ok/30 bg-ok/10 p-3 text-sm text-ok" role="status" x-text="msg"></p>

    <p x-show="otherKey" x-cloak class="mb-4 rounded-lg bg-warn/15 p-3 text-sm text-warn">The wallet in this browser is not the one registered for your account, so new credentials cannot be opened here. Restore the newest backup, or use "Forgot your passphrase?" after locking to start again.</p>

    <div x-show="state === 'loading'" class="card text-sm text-muted">Opening wallet…</div>

    <form x-show="state === 'setup'" x-cloak @submit.prevent="setup()" class="card max-w-lg space-y-4">
        <h2 class="text-lg font-bold">Set up your wallet</h2>
        <p class="text-sm text-muted">Your credentials are stored encrypted in this browser. The passphrase never leaves your device and KUET cannot recover it. If you lose both the passphrase and a backup, KUET must re-issue your credentials. Use the same browser each time, and export a backup.</p>
        @if($ref->wallet_public_key)<p class="rounded-lg bg-warn/15 p-3 text-sm text-warn">A wallet key is already registered for your account, but this browser has no wallet. Restore a backup below, or set up a new wallet (KUET then has to re-issue your credentials).</p>@endif
        <div><label class="label" for="p1">Passphrase (12+ characters)</label><input class="input" id="p1" type="password" x-model="pass" autocomplete="new-password" required></div>
        <div><label class="label" for="p2">Confirm passphrase</label><input class="input" id="p2" type="password" x-model="pass2" autocomplete="new-password" required></div>
        <template x-if="cfg.serverKey"><div><label class="label" for="ap">Account password (the one you sign in with)</label><input class="input" id="ap" type="password" x-model="accountPassword" autocomplete="current-password" required></div></template>
        <button class="btn-primary" :disabled="busy" type="submit"><span x-text="busy ? 'Setting up…' : 'Create wallet'"></span></button>
    </form>

    <form x-show="state === 'locked' && !forgot" x-cloak @submit.prevent="unlock()" class="card max-w-lg space-y-4">
        <h2 class="text-lg font-bold">Unlock wallet</h2>
        <p class="text-sm text-muted">Asked once after you sign in. The wallet then stays open until you sign out or press Lock.</p>
        <div><label class="label" for="pu">Passphrase</label><input class="input" id="pu" type="password" x-model="pass" autocomplete="current-password" required></div>
        <div class="flex flex-wrap items-center gap-4">
            <button class="btn-primary" :disabled="busy" type="submit"><span x-text="busy ? 'Unlocking…' : 'Unlock'"></span></button>
            <button class="text-sm text-kuet underline" type="button" @click="forgot = true; pass = ''; err = ''">Forgot your passphrase?</button>
        </div>
    </form>

    <form x-show="state === 'locked' && forgot" x-cloak @submit.prevent="reset()" class="card max-w-lg space-y-4">
        <h2 class="text-lg font-bold">Forgot your passphrase</h2>
        <p class="text-sm text-muted">Nobody can recover it, including KUET. You can start a new wallet with a new passphrase:</p>
        <ol class="list-decimal space-y-1 pl-5 text-sm text-muted">
            <li>The locked credentials are removed from this browser.</li>
            <li>KUET staff are asked to issue a new version of each active credential.</li>
            <li>The new versions arrive in this new wallet.</li>
        </ol>
        <p class="text-sm text-muted">If you might remember the old passphrase later, <button class="text-kuet underline" type="button" @click="exportBackup()">download the locked wallet</button> first.</p>
        <div><label class="label" for="r1">New passphrase (12+ characters)</label><input class="input" id="r1" type="password" x-model="pass" autocomplete="new-password"></div>
        <div><label class="label" for="r2">Confirm new passphrase</label><input class="input" id="r2" type="password" x-model="pass2" autocomplete="new-password"></div>
        <template x-if="cfg.serverKey"><div><label class="label" for="r3">Account password (the one you sign in with)</label><input class="input" id="r3" type="password" x-model="accountPassword" autocomplete="current-password"></div></template>
        <div class="flex flex-wrap gap-3">
            <button class="btn-danger" :disabled="busy" type="submit"><span x-text="busy ? 'Working…' : 'Start a new wallet'"></span></button>
            <button class="btn-ghost" type="button" @click="forgot = false; pass = pass2 = accountPassword = ''; err = ''">Back</button>
        </div>
    </form>

    <div x-show="state === 'unlocked'" x-cloak>
        <div class="mb-4 flex flex-wrap gap-2">
            <button class="btn-ghost" @click="refresh()">Check for new credentials</button>
            <button class="btn-ghost" @click="exportBackup()">Export encrypted backup</button>
            <button class="btn-ghost" @click="lock()">Lock</button>
        </div>
        <div class="space-y-3">
            <template x-for="r in rows" :key="r.credential_id">
                <div class="card flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <a class="font-mono text-sm font-semibold underline" :href="'{{ url('/student/credentials') }}/' + r.credential_id" x-text="r.credential_id"></a>
                        <p class="text-xs text-muted">Issued <span x-text="r.issue_date"></span> · v<span x-text="r.version"></span> · <span x-text="r.issuer"></span></p>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="badge" :class="r.status === 'active' ? 'bg-ok/10 text-ok' : 'bg-bad/10 text-bad'" x-text="r.status"></span>
                        <span class="badge bg-warn/15 text-warn" x-show="r.needs_reissue">Waiting for KUET to re-issue</span>
                        <span class="badge bg-slate-soft text-muted" x-show="!r.pkg && !r.needs_reissue">Package missing</span>
                        <span class="badge bg-warn/15 text-warn" x-show="r.pkg && !r.inSync">Older version held</span>
                        <button class="btn-ghost !py-1" x-show="r.pkg" @click="exportBackup(r.credential_id)">Download package</button>
                    </div>
                </div>
            </template>
            <p x-show="rows.length === 0" class="card text-sm text-muted">No credentials yet. When KUET issues one it arrives here on its own while the wallet is unlocked.</p>
        </div>
    </div>

    <div class="card mt-8 max-w-lg">
        <h2 class="font-bold">Restore from backup</h2>
        <p class="mt-1 text-sm text-muted">Select an <code>.aqbackup</code> file exported from your wallet. You will need its passphrase.</p>
        <input class="mt-3 text-sm" type="file" accept=".aqbackup,application/json" @change="restore($event)" aria-label="Backup file">
    </div>
</div>
</x-layouts.app>
