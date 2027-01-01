/** Stage time: 2:31.70, or 1:02:31.70 over an hour. */
export function fmtTime(s: number | null | undefined, decimals = 2): string {
  if (s === null || s === undefined || !isFinite(s) || s <= 0) return '–';
  const f = 10 ** decimals;
  let t = Math.round(s * f) / f;
  const h = Math.floor(t / 3600);
  t -= h * 3600;
  const m = Math.floor(t / 60);
  const sec = t - m * 60;
  const ss = sec.toFixed(decimals).padStart(decimals ? decimals + 3 : 2, '0');
  return h ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
}

/** Gap to the leader or car ahead: +4.70, +1:02.30. */
export function fmtGap(s: number | null | undefined): string {
  if (s === null || s === undefined || s <= 0) return '';
  return '+' + (s < 60 ? s.toFixed(2) : fmtTime(s));
}

/** Penalty: +10s, +1:30. */
export function fmtPen(s: number): string {
  if (!s || s <= 0) return '';
  const r = Math.round(s);
  return r < 60 ? `+${r}s` : `+${Math.floor(r / 60)}:${String(r % 60).padStart(2, '0')}`;
}

/** "14:05" from "2026-12-26 14:05:31.200". */
export function clock(at: string): string {
  const m = /(\d{2}):(\d{2})/.exec(at.slice(10));
  return m ? `${m[1]}:${m[2]}` : at;
}

/** Days / hours / minutes / seconds left until a moment. */
export function countdown(to: number, now: number) {
  const d = Math.max(0, Math.floor((to - now) / 1000));
  return { days: Math.floor(d / 86400), hours: Math.floor((d % 86400) / 3600), mins: Math.floor((d % 3600) / 60), secs: d % 60, over: to <= now };
}

/** Flag emoji from a nationality code (UG, UGA, KEN…). */
export function flag(code: string): string {
  const three: Record<string, string> = { UGA: 'UG', KEN: 'KE', TZA: 'TZ', TAN: 'TZ', RWA: 'RW', BDI: 'BI', SSD: 'SS', COD: 'CD', ZAF: 'ZA', RSA: 'ZA', GBR: 'GB', USA: 'US', UK: 'GB' };
  let c = (code || '').trim().toUpperCase();
  c = three[c] ?? c;
  if (!/^[A-Z]{2}$/.test(c)) return '';
  return String.fromCodePoint(0x1f1e6 + c.charCodeAt(0) - 65, 0x1f1e6 + c.charCodeAt(1) - 65);
}

/** "Saved 3 min ago" for data shown from the phone's copy. */
export function ago(ms: number, now = Date.now()): string {
  const m = Math.round((now - ms) / 60000);
  if (m < 1) return 'just now';
  if (m < 60) return `${m} min ago`;
  const h = Math.round(m / 60);
  if (h < 24) return `${h} h ago`;
  return `${Math.round(h / 24)} days ago`;
}
