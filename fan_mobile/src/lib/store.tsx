/**
 * App-wide state: which event is open, the events list, and the cars this fan follows.
 * The chosen event and followed cars are kept on the phone.
 */
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { api, keys, peek, saveForOffline, type EventCard } from './api';
import { offlineEvery, useSettings } from './settings';

type Store = {
  events: EventCard[];
  eventsError: boolean;
  eventId: number | null;
  event: EventCard | null;
  setEventId: (id: number) => void;
  refreshEvents: () => Promise<void>;
  following: string[];
  toggleFollow: (car: string) => void;
  isFollowing: (car: string) => boolean;
};

const Ctx = createContext<Store | null>(null);

export function StoreProvider({ children }: { children: ReactNode }) {
  const [events, setEvents] = useState<EventCard[]>([]);
  const [eventsError, setEventsError] = useState(false);
  const [eventId, setEventIdState] = useState<number | null>(null);
  const [following, setFollowing] = useState<string[]>([]);

  const refreshEvents = useCallback(async () => {
    try {
      const r = await api.events();
      setEvents(r.data.events);
      setEventsError(false);
      setEventIdState((cur) => {
        if (cur && r.data.events.some((e) => e.id === cur)) return cur;
        return r.data.featured ?? r.data.events[0]?.id ?? null;
      });
    } catch {
      setEventsError(true);
    }
  }, []);

  useEffect(() => {
    (async () => {
      const [saved, fol, cached] = await Promise.all([
        AsyncStorage.getItem('rh:eventId').catch(() => null),
        AsyncStorage.getItem('rh:following').catch(() => null),
        peek<{ featured: number | null; events: EventCard[] }>(keys.events),
      ]);
      if (fol) setFollowing(JSON.parse(fol) as string[]);
      if (cached) setEvents(cached.data.events);
      const id = saved ? Number(saved) : cached?.data.featured ?? null;
      if (id) setEventIdState(id);
      refreshEvents();
    })();
  }, [refreshEvents]);

  // Keep a copy of the open event on the phone for stages with no signal (again every 10 minutes while open,
  // every 30 in low-data mode).
  const settings = useSettings();
  const every = offlineEvery(settings);
  useEffect(() => {
    if (!eventId) return;
    const first = setTimeout(() => { saveForOffline(eventId).catch(() => {}); }, 4000);
    const t = setInterval(() => { saveForOffline(eventId).catch(() => {}); }, every);
    return () => { clearTimeout(first); clearInterval(t); };
  }, [eventId, every]);

  const setEventId = useCallback((id: number) => {
    setEventIdState(id);
    AsyncStorage.setItem('rh:eventId', String(id)).catch(() => {});
  }, []);

  const toggleFollow = useCallback((car: string) => {
    setFollowing((cur) => {
      const next = cur.includes(car) ? cur.filter((c) => c !== car) : [...cur, car];
      AsyncStorage.setItem('rh:following', JSON.stringify(next)).catch(() => {});
      return next;
    });
  }, []);

  const value = useMemo<Store>(
    () => ({
      events,
      eventsError,
      eventId,
      event: events.find((e) => e.id === eventId) ?? null,
      setEventId,
      refreshEvents,
      following,
      toggleFollow,
      isFollowing: (car: string) => following.includes(car),
    }),
    [events, eventsError, eventId, setEventId, refreshEvents, following, toggleFollow],
  );
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export function useStore(): Store {
  const s = useContext(Ctx);
  if (!s) throw new Error('StoreProvider missing');
  return s;
}
