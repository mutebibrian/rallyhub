/**
 * Fan membership, the same as on fan.rally-hub.app (api/fan_pay.php):
 * a 10-day free trial (name + phone, no payment) and the paid packages (Per Rally, Monthly, Yearly, paid with KCB Pay).
 * This phone's membership key (token) and the package it has are kept on the phone.
 */
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { API_BASE } from './api';

export type Plan = { name: string; price: number; period: string; badge: string; benefits: string[] };
export type Partner = { name: string; offer: string; where?: string };
export type Plans = { plans: Record<string, Plan>; free: string[]; test: boolean; trial_days: number; partners?: Partner[] };
export type Sub = { ref: string; plan: string; event_id: number | null; amount: number; status: string; provider: string; starts_at: string; expires_at: string };
export type KcbPay = { ussd: string; merchant_code: string; amount: number; reference: string };
export type Contact = { name: string; phone: string };

const PAY = API_BASE + 'api/fan_pay.php';
const K = { token: 'rh:fan:token', subs: 'rh:fan:subs', plans: 'rh:fan:plans', welcomed: 'rh:fan:welcomed', trialUsed: 'rh:fan:trialUsed', contact: 'rh:fan:contact', pending: 'rh:fan:pending' };

/** "2027-01-11 18:00:00" in Uganda time → milliseconds. */
export const eat = (s: string) => Date.parse(String(s).replace(' ', 'T') + '+03:00');
export const ugx = (n: number) => Number(n).toLocaleString('en-US') + '/=';
export const validPhone = (p: string) => /^(\+?256|0)?7\d{8}$/.test(p.replace(/[\s-]/g, ''));

async function call<T>(path: string, body?: object): Promise<T & { ok?: boolean; error?: string; used?: boolean }> {
  const ctl = new AbortController();
  const t = setTimeout(() => ctl.abort(), 20000);
  try {
    const r = await fetch(PAY + path, body
      ? { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body), signal: ctl.signal }
      : { headers: { Accept: 'application/json' }, signal: ctl.signal });
    return (await r.json()) as T & { ok?: boolean; error?: string; used?: boolean };
  } finally {
    clearTimeout(t);
  }
}

type Member = {
  ready: boolean;
  welcomed: boolean;
  markWelcomed: () => void;
  plans: Plans | null;
  loadPlans: () => Promise<Plans | null>;
  subs: Sub[];
  /** The package that is on now (the one that lasts longest). */
  active: Sub | null;
  isMember: boolean;
  /** This phone's membership key, sent with members-only requests. */
  token: string;
  onTrial: boolean;
  trialUsed: boolean;
  daysLeft: number;
  contact: Contact;
  pending: { ref: string; plan: string; kcb: KcbPay } | null;
  startTrial: (plan: string, c: Contact, eventId: number | null) => Promise<void>;
  subscribe: (plan: string, c: Contact, eventId: number | null) => Promise<{ paid: boolean; kcb?: KcbPay; ref: string }>;
  checkPayment: () => Promise<'paid' | 'pending' | 'unknown'>;
  refresh: () => Promise<void>;
};

const Ctx = createContext<Member | null>(null);

export function MemberProvider({ children }: { children: ReactNode }) {
  const [ready, setReady] = useState(false);
  const [token, setToken] = useState('');
  const [subs, setSubs] = useState<Sub[]>([]);
  const [plans, setPlans] = useState<Plans | null>(null);
  const [welcomed, setWelcomed] = useState(true);
  const [trialUsed, setTrialUsed] = useState(false);
  const [contact, setContact] = useState<Contact>({ name: '', phone: '' });
  const [pending, setPending] = useState<Member['pending']>(null);
  const [now, setNow] = useState(0);

  useEffect(() => {
    const tick = () => setNow(Date.now());
    const first = setTimeout(tick, 0);
    const t = setInterval(tick, 60000);
    return () => { clearTimeout(first); clearInterval(t); };
  }, []);

  const saveSubs = useCallback((list: Sub[]) => {
    setSubs(list);
    AsyncStorage.setItem(K.subs, JSON.stringify(list)).catch(() => {});
    if (list.some((x) => x.provider === 'trial')) { setTrialUsed(true); AsyncStorage.setItem(K.trialUsed, '1').catch(() => {}); }
  }, []);

  const saveToken = useCallback((t: string) => {
    if (!/^[a-f0-9]{40}$/.test(t)) return;
    setToken(t);
    AsyncStorage.setItem(K.token, t).catch(() => {});
  }, []);

  const refreshWith = useCallback(async (t: string) => {
    if (!t) return;
    try {
      const j = await call<{ subscriptions: Sub[] }>('?a=status&token=' + t);
      if (j.ok) saveSubs(j.subscriptions ?? []);
    } catch { /* keep the saved copy */ }
  }, [saveSubs]);

  useEffect(() => {
    (async () => {
      const v = await AsyncStorage.multiGet(Object.values(K)).catch(() => [] as [string, string | null][]);
      const m = Object.fromEntries(v) as Record<string, string | null>;
      const t = m[K.token] ?? '';
      if (t) setToken(t);
      if (m[K.subs]) setSubs(JSON.parse(m[K.subs]!) as Sub[]);
      if (m[K.plans]) setPlans(JSON.parse(m[K.plans]!) as Plans);
      setWelcomed(!!m[K.welcomed]);
      setTrialUsed(!!m[K.trialUsed]);
      if (m[K.contact]) setContact(JSON.parse(m[K.contact]!) as Contact);
      if (m[K.pending]) setPending(JSON.parse(m[K.pending]!) as Member['pending']);
      setReady(true);
      refreshWith(t);
    })();
  }, [refreshWith]);

  const loadPlans = useCallback(async () => {
    try {
      const j = await call<Plans>('?a=plans');
      if (j.plans) {
        const p: Plans = { plans: j.plans, free: j.free ?? [], test: !!j.test, trial_days: j.trial_days ?? 10 };
        setPlans(p);
        AsyncStorage.setItem(K.plans, JSON.stringify(p)).catch(() => {});
        return p;
      }
    } catch { /* fall back to the saved copy */ }
    return plans;
  }, [plans]);

  const keepContact = useCallback((c: Contact) => {
    setContact(c);
    AsyncStorage.setItem(K.contact, JSON.stringify(c)).catch(() => {});
  }, []);

  const startTrial = useCallback(async (plan: string, c: Contact, eventId: number | null) => {
    keepContact(c);
    let j;
    try {
      j = await call<{ token: string; subscriptions: Sub[] }>('?a=trial', { plan, name: c.name, phone: c.phone, event_id: eventId, token });
    } catch {
      throw new Error('No connection. Check your internet and try again.');
    }
    if (!j.ok) {
      if (j.used) { setTrialUsed(true); AsyncStorage.setItem(K.trialUsed, '1').catch(() => {}); }
      throw new Error(j.error || 'The free trial could not be started.');
    }
    saveToken(j.token);
    saveSubs(j.subscriptions ?? []);
  }, [keepContact, saveSubs, saveToken, token]);

  const subscribe = useCallback(async (plan: string, c: Contact, eventId: number | null) => {
    keepContact(c);
    let j;
    try {
      j = await call<{ token: string; ref: string; status: string; pending?: boolean; kcb?: KcbPay; subscriptions?: Sub[] }>(
        '?a=subscribe', { plan, name: c.name, phone: c.phone, method: 'kcb', event_id: eventId, token });
    } catch {
      throw new Error('No connection. Check your internet and try again.');
    }
    if (!j.ok) throw new Error(j.error || 'The payment could not be started.');
    saveToken(j.token);
    if (j.status === 'paid') { saveSubs(j.subscriptions ?? []); return { paid: true, ref: j.ref }; }
    const p = { ref: j.ref, plan, kcb: j.kcb! };
    setPending(p);
    AsyncStorage.setItem(K.pending, JSON.stringify(p)).catch(() => {});
    return { paid: false, kcb: j.kcb, ref: j.ref };
  }, [keepContact, saveSubs, saveToken, token]);

  const checkPayment = useCallback(async () => {
    if (!pending || !token) return 'unknown' as const;
    try {
      const j = await call<{ subscriptions: Sub[]; payment: string | null }>(`?a=status&token=${token}&ref=${encodeURIComponent(pending.ref)}`);
      if (j.ok) saveSubs(j.subscriptions ?? []);
      if (j.payment === 'paid') { setPending(null); AsyncStorage.removeItem(K.pending).catch(() => {}); return 'paid' as const; }
      return 'pending' as const;
    } catch {
      return 'unknown' as const;
    }
  }, [pending, token, saveSubs]);

  const markWelcomed = useCallback(() => {
    setWelcomed(true);
    AsyncStorage.setItem(K.welcomed, '1').catch(() => {});
  }, []);

  const value = useMemo<Member>(() => {
    const live = now ? subs.filter((x) => eat(x.expires_at) > now) : subs;
    const active = live.slice().sort((a, b) => eat(b.expires_at) - eat(a.expires_at))[0] ?? null;
    const daysLeft = active && now ? Math.max(0, Math.ceil((eat(active.expires_at) - now) / 864e5)) : 0;
    return {
      ready, welcomed, markWelcomed, plans, loadPlans, subs, active, token,
      isMember: !!active, onTrial: !!active && active.provider === 'trial', trialUsed, daysLeft, contact, pending,
      startTrial, subscribe, checkPayment, refresh: () => refreshWith(token),
    };
  }, [ready, welcomed, markWelcomed, plans, loadPlans, subs, now, trialUsed, contact, pending, startTrial, subscribe, checkPayment, refreshWith, token]);

  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useMember(): Member {
  const m = useContext(Ctx);
  if (!m) throw new Error('MemberProvider missing');
  return m;
}
