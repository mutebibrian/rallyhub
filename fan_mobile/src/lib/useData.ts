import { useCallback, useEffect, useState } from 'react';
import { AppState } from 'react-native';
import { peek, type Loaded } from './api';

type Held<T> = { key: string | null; data: T | null; cached: boolean; savedAt: number; error: boolean };

/**
 * Loads data for a screen: shows the phone's copy at once, then the fresh one.
 * With `every` (ms) it reloads on its own while the app is open.
 * `loader` must keep its identity between renders (useCallback).
 */
export function useData<T>(key: string | null, loader: (() => Promise<Loaded<T>>) | null, every = 0) {
  const [held, setHeld] = useState<Held<T>>({ key: null, data: null, cached: false, savedAt: 0, error: false });
  const [busy, setBusy] = useState<{ key: string | null; pull: boolean } | null>(null);

  const run = useCallback(async (pull = false) => {
    if (!loader || !key) return;
    setBusy({ key, pull });
    try {
      const r = await loader();
      setHeld({ key, data: r.data, cached: r.cached, savedAt: r.savedAt, error: false });
    } catch {
      setHeld((h) => (h.key === key ? { ...h, error: true } : { key, data: null, cached: false, savedAt: 0, error: true }));
    } finally {
      setBusy(null);
    }
  }, [key, loader]);

  useEffect(() => {
    if (!key) return;
    let alive = true;
    peek<T>(key).then((c) => {
      if (alive && c) setHeld((h) => (h.key === key && h.data ? h : { key, data: c.data, cached: true, savedAt: c.savedAt, error: false }));
    });
    const t = setTimeout(() => run(), 0);
    return () => { alive = false; clearTimeout(t); };
  }, [key, run]);

  useEffect(() => {
    if (!every || !key) return;
    const t = setInterval(() => { if (AppState.currentState === 'active') run(); }, every);
    return () => clearInterval(t);
  }, [every, key, run]);

  const mine = held.key === key;
  return {
    data: mine ? held.data : null,
    cached: mine && held.cached,
    savedAt: mine ? held.savedAt : 0,
    error: mine && held.error,
    loading: !!busy && busy.key === key && !busy.pull,
    refreshing: !!busy && busy.key === key && busy.pull,
    reload: run,
    refresh: () => run(true),
  };
}
