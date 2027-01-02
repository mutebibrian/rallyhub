/**
 * The fan's own app settings, kept on the phone:
 *  - lowData: for weak or costly mobile data. Photos and posters load only when tapped, live screens
 *    update at most once a minute and the offline copy is refreshed every 30 minutes instead of 10.
 *  - updates: how often live screens refresh by themselves ('auto' = as each screen needs,
 *    'minute' = at most once a minute, 'manual' = only when the fan pulls down).
 */
import { useSyncExternalStore } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';

export type Updates = 'auto' | 'minute' | 'manual';
export type Settings = { lowData: boolean; updates: Updates };

const KEY = 'rh:settings';
let current: Settings = { lowData: false, updates: 'auto' };
const listeners = new Set<() => void>();

AsyncStorage.getItem(KEY).then((s) => {
  if (!s) return;
  try { current = { ...current, ...(JSON.parse(s) as Partial<Settings>) }; listeners.forEach((l) => l()); } catch { /* keep defaults */ }
}).catch(() => {});

export function getSettings(): Settings { return current; }

export function setSettings(patch: Partial<Settings>): void {
  current = { ...current, ...patch };
  AsyncStorage.setItem(KEY, JSON.stringify(current)).catch(() => {});
  listeners.forEach((l) => l());
}

function subscribe(l: () => void) { listeners.add(l); return () => { listeners.delete(l); }; }

export function useSettings(): Settings {
  return useSyncExternalStore(subscribe, getSettings, getSettings);
}

/** How often a screen that wants to refresh every `ms` actually refreshes with these settings (0 = never by itself). */
export function refreshEvery(ms: number, s: Settings = current): number {
  if (!ms || s.updates === 'manual') return 0;
  if (s.updates === 'minute' || s.lowData) return Math.max(ms, 60000);
  return ms;
}

/** How often the offline copy of the open event is refreshed. */
export function offlineEvery(s: Settings = current): number {
  return s.lowData ? 30 * 60 * 1000 : 10 * 60 * 1000;
}
