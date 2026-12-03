export const studentLookup = (cfg) => ({
    msg: '', bad: false,
    async check(ref) {
        ref = ref.trim();
        if (!ref) { this.msg = ''; return; }
        try {
            const r = await fetch(cfg.url.replace('__REF__', encodeURIComponent(ref)), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!r.ok) { this.bad = true; this.msg = 'No active student with this reference.'; return; }
            const d = await r.json();
            this.bad = !d.wallet_ready || d.unconfirmed;
            this.msg = (d.name || 'Unnamed') + (d.department ? ' · ' + d.department : '') + (d.wallet_ready ? '' : ' · wallet not set up yet') +
                (d.unconfirmed ? ' · self-registered, not yet confirmed on the Students page' : '');
            if (d.programme_code) document.getElementById('programme_code').value = d.programme_code;
        } catch { this.msg = ''; }
    },
});
