export const studentForm = (cfg) => ({
    role: cfg.role || 'student',
    name: cfg.name || '',
    roll: cfg.roll || '',
    email: cfg.email || '',
    get suggested() {
        const last = this.name.trim().split(/\s+/).pop() || '';
        const surname = last.normalize('NFD').toLowerCase().replace(/[^a-z]/g, '');
        return surname && /^\d{7}$/.test(this.roll.trim()) ? `${surname}${this.roll.trim()}@${cfg.domain}` : '';
    },
});
