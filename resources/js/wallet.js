import { forgetKeys, recallKeys, rememberKeys } from './wallet-session';

const enc = new TextEncoder();
const dec = new TextDecoder();
const b64 = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf)));
const unb64 = (s) => Uint8Array.from(atob(s), (c) => c.charCodeAt(0));
const ITER = 600000;

const SHARED_DB = 'academiq-wallet';
const LADDER = [200, 250, 300, 325, 350, 375, 400];
const FLAG = { year: 7, institution: 8, degree: 9, department: 10 };
let dbName = SHARED_DB;

const idb = (name) => new Promise((res, rej) => {
    const r = indexedDB.open(name, 1);
    r.onupgradeneeded = () => { r.result.createObjectStore('meta'); r.result.createObjectStore('packages', { keyPath: 'id' }); };
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
});
const tx = async (store, mode, fn, name = dbName) => {
    const db = await idb(name);
    return new Promise((res, rej) => {
        const t = db.transaction(store, mode);
        const out = fn(t.objectStore(store));
        t.oncomplete = () => res(out?.result);
        t.onerror = () => rej(t.error);
    });
};

async function deriveKey(pass, salt) {
    const base = await crypto.subtle.importKey('raw', enc.encode(pass), 'PBKDF2', false, ['deriveKey']);
    return crypto.subtle.deriveKey({ name: 'PBKDF2', salt, iterations: ITER, hash: 'SHA-256' }, base, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
}
async function seal(key, bytes) {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    return { iv: b64(iv), ct: b64(await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, bytes)) };
}
const open = (key, o) => crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(o.iv) }, key, unb64(o.ct));

async function openEnvelope(priv, env) {
    const epk = await crypto.subtle.importKey('raw', unb64(env.epk), { name: 'ECDH', namedCurve: 'P-256' }, false, []);
    const secret = await crypto.subtle.deriveBits({ name: 'ECDH', public: epk }, priv, 256);
    const hk = await crypto.subtle.importKey('raw', secret, 'HKDF', false, ['deriveKey']);
    const key = await crypto.subtle.deriveKey({ name: 'HKDF', hash: 'SHA-256', salt: new Uint8Array(0), info: enc.encode('academiq-delivery-v1') }, hk, { name: 'AES-GCM', length: 256 }, false, ['decrypt']);
    return JSON.parse(dec.decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(env.iv) }, key, unb64(env.ct))));
}

async function adoptSharedWallet(serverKey) {
    if (!serverKey || await tx('meta', 'readonly', (s) => s.get('main'))) return;
    if (indexedDB.databases && !(await indexedDB.databases()).some((d) => d.name === SHARED_DB)) return;
    const meta = await tx('meta', 'readonly', (s) => s.get('main'), SHARED_DB);
    if (meta?.pub !== serverKey) return;
    for (const p of await tx('packages', 'readonly', (s) => s.getAll(), SHARED_DB)) await tx('packages', 'readwrite', (s) => s.put(p));
    await tx('meta', 'readwrite', (s) => s.put(meta, 'main'));
}

function claimsetInput(p, publicInputs) {
    const [credential_id, student_reference, cgpa_x100, programme_code, degree_category, issue_date, credential_version, salt] = p.fields;
    const names = ['bind', 'sel_cgpa', 'sel_year', 'sel_inst', 'sel_deg', 'sel_prog', 'rev_cgpa', 'year_lo', 'year_hi', 'inst_expected', 'deg_expected', 'prog_expected'];
    return {
        credential_id, student_reference, cgpa_x100, programme_code, degree_category, issue_date, credential_version, salt,
        institution_code: String(p.profile.institution_code), passing_year: String(p.profile.passing_year),
        R8x: p.signature_v2.R8[0], R8y: p.signature_v2.R8[1], S: p.signature_v2.S,
        commitment_v2: p.commitment_v2, Ax: p.issuer.pub[0], Ay: p.issuer.pub[1],
        ...Object.fromEntries(names.map((n, i) => [n, publicInputs[i]])),
    };
}

const meets = (signals, c) => signals[c.key === 'cgpa' ? LADDER.indexOf(Number(c.value)) : FLAG[c.key]] === '1';

const csrf = () => document.querySelector('meta[name=csrf-token]')?.content;
const api = async (url, method = 'GET', body) => {
    const r = await fetch(url, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() }, body: body ? JSON.stringify(body) : undefined, credentials: 'same-origin' });
    if (!r.ok) throw Object.assign(new Error((await r.json().catch(() => ({}))).message || r.statusText), { status: r.status });
    return r.json();
};

export default (cfg) => ({
    cfg,
    state: 'loading',
    pass: '', pass2: '', accountPassword: '', forgot: false, busy: false, msg: '', err: '', otherKey: false,
    key: null, priv: null, local: [], server: [],

    async init() {
        try {
            dbName = `${SHARED_DB}-${this.cfg.owner}`;
            await adoptSharedWallet(this.cfg.serverKey);
            const meta = await tx('meta', 'readonly', (s) => s.get('main'));
            if (!meta) return (this.state = 'setup');
            this.otherKey = Boolean(this.cfg.serverKey) && meta.pub !== this.cfg.serverKey;
            const saved = await recallKeys().catch(() => null);
            if (!saved || saved.pub !== meta.pub) return (this.state = 'locked');
            this.key = saved.key;
            this.priv = saved.priv;
            this.state = 'unlocked';
            await this.refresh();
        } catch (e) { this.err = e.message; this.state = 'locked'; }
    },

    importPrivate(pkcs8) {
        return crypto.subtle.importKey('pkcs8', pkcs8, { name: 'ECDH', namedCurve: 'P-256' }, false, ['deriveBits']);
    },

    async createWallet() {
        const replace = Boolean(this.cfg.serverKey);
        if (this.pass.length < 12) throw new Error('Passphrase must be at least 12 characters.');
        if (this.pass !== this.pass2) throw new Error('Passphrases do not match.');
        if (replace && !this.accountPassword) throw new Error('Enter your account password to replace the wallet key.');
        const kp = await crypto.subtle.generateKey({ name: 'ECDH', namedCurve: 'P-256' }, true, ['deriveBits']);
        const salt = crypto.getRandomValues(new Uint8Array(16));
        const key = await deriveKey(this.pass, salt);
        const pkcs8 = await crypto.subtle.exportKey('pkcs8', kp.privateKey);
        const wrapped = await seal(key, pkcs8);
        const pub = b64(await crypto.subtle.exportKey('raw', kp.publicKey));
        await api(this.cfg.keyUrl, 'POST', { public_key_b64: pub, replace, password: replace ? this.accountPassword : undefined });
        await tx('packages', 'readwrite', (s) => s.clear());
        await tx('meta', 'readwrite', (s) => s.put({ salt: b64(salt), wrapped, pub }, 'main'));
        this.cfg.serverKey = pub;
        this.otherKey = false;
        this.key = key;
        this.priv = await this.importPrivate(pkcs8);
        await rememberKeys(this.key, this.priv, pub).catch(() => {});
        this.pass = this.pass2 = this.accountPassword = '';
        this.local = [];
        this.state = 'unlocked';
    },

    async setup() {
        this.err = '';
        if (this.cfg.serverKey && !confirm('Your account already has a wallet key registered elsewhere. Replacing it discards undelivered credentials and KUET will have to re-issue your credentials. Continue?')) return;
        this.busy = true;
        try {
            await this.createWallet();
            await this.refresh();
        } catch (e) { this.err = e.message; } finally { this.busy = false; }
    },

    async reset() {
        this.err = '';
        if (!confirm('Start a new wallet? The credentials in the locked wallet are removed from this browser and KUET has to re-issue them.')) return;
        this.busy = true;
        try {
            await this.createWallet();
            this.forgot = false;
            await this.refresh();
            this.msg = 'New wallet created. KUET has been asked to re-issue your credentials.';
        } catch (e) { this.err = e.message; } finally { this.busy = false; }
    },

    async unlock() {
        this.err = '';
        this.busy = true;
        try {
            const meta = await tx('meta', 'readonly', (s) => s.get('main'));
            const key = await deriveKey(this.pass, unb64(meta.salt));
            const pkcs8 = await open(key, meta.wrapped).catch(() => { throw new Error('Wrong passphrase.'); });
            this.key = key;
            this.priv = await this.importPrivate(pkcs8);
            await rememberKeys(this.key, this.priv, meta.pub).catch(() => {});
            this.pass = '';
            this.state = 'unlocked';
            await this.refresh();
        } catch (e) { this.err = e.message; } finally { this.busy = false; }
    },

    async lock() {
        await forgetKeys().catch(() => {});
        this.key = this.priv = null;
        this.local = [];
        this.state = 'locked';
    },

    async refresh() {
        this.err = '';
        try {
            this.server = await api(this.cfg.credentialsUrl);
            const pending = await api(this.cfg.deliveriesUrl);
            const received = [];
            let unreadable = 0;
            for (const d of pending) {
                const pkg = await openEnvelope(this.priv, d.envelope).catch(() => null);
                if (!pkg) { unreadable++; continue; }
                const rec = { id: `${pkg.credential_id}:${pkg.credential_version}`, credential_id: pkg.credential_id, version: pkg.credential_version, ...(await seal(this.key, enc.encode(JSON.stringify(pkg)))) };
                await tx('packages', 'readwrite', (s) => s.put(rec));
                await api(this.cfg.ackUrl.replace('__ID__', d.id), 'POST').catch((e) => { if (e.status !== 404) throw e; });
                received.push(`${pkg.credential_id} v${pkg.credential_version}`);
            }
            if (received.length) this.msg = `Received ${received.join(', ')}.`;
            if (unreadable) this.err = `${unreadable} waiting credential(s) were sealed for a different wallet key and cannot be opened here.`;
            const rows = await tx('packages', 'readonly', (s) => s.getAll());
            const pk = [];
            for (const r of rows) pk.push(JSON.parse(dec.decode(await open(this.key, r))));
            this.local = pk;
        } catch (e) { this.err = e.message; }
    },

    get rows() {
        return this.server.map((s) => {
            const pkg = this.local.filter((p) => p.credential_id === s.credential_id).sort((a, b) => b.credential_version - a.credential_version)[0];
            return { ...s, pkg, inSync: pkg && pkg.credential_version === s.version && pkg.commitment === s.commitment };
        });
    },

    proving: false, proofDone: false, proofStatus: '', proofOk: false,

    async prove() {
        this.err = this.proofStatus = '';
        this.proving = true;
        try {
            await this.refresh();
            const instr = await api(this.cfg.instructionUrl);
            const combined = instr.mode === 'combined';
            const row = this.rows.find((r) => r.status === 'active' && r.inSync && (!combined || r.pkg.commitment_v2));
            if (!row) throw new Error('No current, active credential package in this wallet. Check the wallet page.');
            const p = row.pkg;
            let input;
            if (combined) {
                input = claimsetInput(p, instr.public_inputs);
            } else {
                const [credential_id, student_reference, cgpa_x100, programme_code, degree_category, issue_date, credential_version, salt] = p.fields;
                input = {
                    credential_id, student_reference, cgpa_x100, programme_code, degree_category, issue_date, credential_version, salt,
                    R8x: p.signature.R8[0], R8y: p.signature.R8[1], S: p.signature.S,
                    commitment: p.commitment, Ax: p.issuer.pub[0], Ay: p.issuer.pub[1],
                    request_id: instr.request_id_field, claim_type: String(instr.claim_type), param: String(instr.param),
                };
            }
            const snarkjs = await import('snarkjs');
            let out;
            try {
                out = await snarkjs.groth16.fullProve(input, instr.wasm_url, instr.zkey_url);
            } catch (e) {
                throw new Error(combined ? 'Could not generate the proof from your credential.' : 'Cannot prove this claim: your credential does not satisfy it.');
            }
            if (combined) {
                const unmet = instr.criteria.filter((c) => !meets(out.publicSignals, c)).map((c) => c.label);
                if (unmet.length && !confirm(`Your credential does not meet: ${unmet.join('; ')}. The employer will see the result of each criterion. Send anyway?`)) {
                    this.proofStatus = 'Nothing was sent.';
                    return;
                }
            }
            const res = await fetch(this.cfg.submitUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ request_id: instr.request_id, credential_id: p.credential_id, circuit_version: instr.circuit_version, proof: out.proof, public_signals: out.publicSignals }),
            });
            const body = await res.json().catch(() => ({}));
            this.proofOk = body.result === 'TRUE';
            this.proofDone = ['TRUE', 'FALSE'].includes(body.result);
            this.proofStatus = `Result: ${body.result || 'ERROR'}. ${body.message || ''}`;
        } catch (e) { this.err = e.message; } finally { this.proving = false; }
    },

    tokenBusy: false,
    async proveClaims(sel) {
        this.err = '';
        this.tokenBusy = true;
        try {
            await this.refresh();
            const active = this.rows.filter((r) => r.status === 'active');
            const row = active.find((r) => r.inSync && r.pkg?.commitment_v2);
            if (!row) {
                if (active.some((r) => !r.pkg)) throw new Error('Your credential package is not in this browser. Open the wallet page and check for new credentials, or restore a backup.');
                if (active.length === 0) throw new Error('You have no active credential.');
                throw new Error('No current credential with claim support in this wallet. Ask KUET to re-issue your credential.');
            }
            const p = row.pkg;
            const instr = await api(this.cfg.prepareUrl, 'POST', { ...sel, credential_id: p.credential_id });
            const input = claimsetInput(p, instr.public_inputs);
            const snarkjs = await import('snarkjs');
            const out = await snarkjs.groth16.fullProve(input, instr.wasm_url, instr.zkey_url).catch(() => { throw new Error('Could not generate the proof from your credential.'); });
            await api(this.cfg.submitUrl, 'POST', { token_id: instr.token_id, credential_id: p.credential_id, proof: out.proof, public_signals: out.publicSignals });
            window.location.href = this.cfg.showUrl.replace('__ID__', instr.token_id);
        } catch (e) { this.err = e.message; this.tokenBusy = false; }
    },

    async exportBackup(credentialId) {
        const meta = await tx('meta', 'readonly', (s) => s.get('main'));
        let pk = await tx('packages', 'readonly', (s) => s.getAll());
        if (credentialId) pk = pk.filter((p) => p.credential_id === credentialId);
        const blob = new Blob([JSON.stringify({ format: 'academiq-wallet-backup-v1', meta, packages: pk })], { type: 'application/json' });
        const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `academiq-${credentialId || 'wallet'}.aqbackup` });
        a.click();
        URL.revokeObjectURL(a.href);
    },

    async restore(ev) {
        this.err = '';
        try {
            const f = JSON.parse(await ev.target.files[0].text());
            if (f.format !== 'academiq-wallet-backup-v1') throw new Error('Not an AcademiQ backup.');
            const existing = await tx('meta', 'readonly', (s) => s.get('main'));
            if (existing && existing.pub !== f.meta.pub && !confirm('This backup belongs to a different wallet key. Replace the current wallet?')) return;
            if (existing && existing.pub !== f.meta.pub) await tx('packages', 'readwrite', (s) => s.clear());
            await tx('meta', 'readwrite', (s) => s.put(f.meta, 'main'));
            for (const p of f.packages) await tx('packages', 'readwrite', (s) => s.put(p));
            await this.lock();
            this.forgot = false;
            this.otherKey = Boolean(this.cfg.serverKey) && f.meta.pub !== this.cfg.serverKey;
            this.msg = 'Backup restored. Unlock with the passphrase it was created with.';
        } catch (e) { this.err = e.message; }
    },
});