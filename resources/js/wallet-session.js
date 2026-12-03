const DB = 'academiq-session';
const STORE = 'keys';

function marker() {
    const [user, token, minutes] = (document.querySelector('meta[name=wallet-session]')?.content || '').split(':');
    return user && token ? { user, token, life: Number(minutes || 120) * 60000 } : null;
}

const connect = () => new Promise((res, rej) => {
    const r = indexedDB.open(DB, 1);
    r.onupgradeneeded = () => r.result.createObjectStore(STORE);
    r.onsuccess = () => res(r.result);
    r.onerror = () => rej(r.error);
});

async function run(mode, fn) {
    const db = await connect();
    return new Promise((res, rej) => {
        const t = db.transaction(STORE, mode);
        const out = fn(t.objectStore(STORE));
        t.oncomplete = () => { db.close(); res(out?.result); };
        t.onerror = () => { db.close(); rej(t.error); };
    });
}

export const forgetKeys = () => run('readwrite', (s) => s.clear());

export async function rememberKeys(key, priv, pub) {
    const m = marker();
    if (!m) return;
    await run('readwrite', (s) => s.put({ token: m.token, key, priv, pub, until: Date.now() + m.life }, m.user));
}

export async function recallKeys() {
    const m = marker();
    if (!m) return null;
    const saved = await run('readonly', (s) => s.get(m.user));
    if (!saved || saved.token !== m.token || saved.until < Date.now()) return null;
    await rememberKeys(saved.key, saved.priv, saved.pub);
    return saved;
}

export async function purgeKeys() {
    const m = marker();
    if (!m) return forgetKeys();
    const mine = await run('readonly', (s) => s.get(m.user));
    const users = await run('readonly', (s) => s.getAllKeys());
    const valid = mine && mine.token === m.token && mine.until >= Date.now();
    for (const u of users) if (u !== m.user || !valid) await run('readwrite', (s) => s.delete(u));
}

export function watchSessionKeys() {
    purgeKeys().catch(() => {});
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!new URL(form.action, location.href).pathname.endsWith('/logout')) return;
        e.preventDefault();
        forgetKeys().catch(() => {}).finally(() => form.submit());
    }, true);
}
