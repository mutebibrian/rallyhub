/**
 * Rally Hub data for the app, from tracking.rally-hub.app (api/fan_app.php and friends).
 * Each answer is also kept on the phone, so the last results still show without a signal.
 */
import AsyncStorage from '@react-native-async-storage/async-storage';

export const API_BASE = 'https://tracking.rally-hub.app/';

export type EventState = 'live' | 'today' | 'upcoming' | 'finished';

export type EventCard = {
  id: number;
  name: string;
  date: string;
  date_text: string;
  venue: string;
  state: EventState;
  poster: string | null;
  round: string | null;
};

export type Stage = { id: number; code: string; name: string; km: number; day: number; cancelled: boolean };

export type EventDetails = EventCard & {
  championship: string;
  start: string | null;
  tagline: string | null;
  organiser: string | null;
  about: string | null;
  notice: string | null;
  map_query: string | null;
  sponsors: { name: string; logo: string }[];
  results_url: string;
  has_times: boolean;
};

export type Crew = {
  car: string;
  driver: string;
  co_driver: string;
  nat: string;
  vehicle: string;
  team: string;
  cls: string;
  cls2: string;
};

export type OverallRow = Crew & {
  pos: number | null;
  time: number;
  penalty: number;
  total: number;
  gap: number | null;
  gap_prev: number | null;
  stages: number;
  missing: string[];
  out: boolean;
  out_status: string;
  out_at: string;
  penalties: string[];
  st: Record<string, [number, number]>;
};

export type StageRow = Crew & {
  pos: number | null;
  time: number | null;
  penalty: number;
  total: number | null;
  gap: number | null;
  gap_prev: number | null;
  speed: number | null;
  status: string;
};

export type ResultSection = { id: number; code: string; name: string; km: number; day: number; finished: number };

export type Results = {
  server: string;
  event_id: number;
  state: EventState;
  categories: string[];
  category: string;
  sections: ResultSection[];
  last_stage: number | null;
  overall: OverallRow[];
  stages: Record<string, StageRow[]>;
};

export type StartEntry = {
  order: number;
  group: number;
  lane: string;
  time: string | null;
  car: string;
  driver: string;
  co_driver: string;
  team: string;
  vehicle: string;
  class: string;
  division: string;
};

export type StartList = { published: boolean; first_start?: string; entries: StartEntry[] };

export type FeedItem = {
  id: string;
  kind: 'start' | 'finish' | 'dnf';
  car: string;
  driver: string;
  code: string;
  stage: string;
  at: string;
  time: number | null;
};

export type MapSpot = { name: string; desc: string; kind: 'view' | 'service' | 'info'; lat: number; lng: number; routes: number[]; km: number | null };
export type MapRoute = { i: number; codes: string[]; name: string; stages: { code: string; date: string | null; time: string | null }[]; pts: [number, number][] };
export type MapData = {
  event_id: number; routes: MapRoute[]; spots: MapSpot[];
  lines: { name: string; pts: [number, number][] }[];
  areas: { name: string; kind: string; pts: [number, number][] }[];
};
export type LiveCar = { car: string; driver: string; lat: number; lng: number; kmh: number; stage: boolean; moving: boolean; at: string };
export type LiveCars = { state: EventState; server?: string; cars: LiveCar[]; note?: string };

export type Loaded<T> = { data: T; cached: boolean; savedAt: number };

async function getJson<T>(path: string): Promise<T> {
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), 15000);
  try {
    const sep = path.includes('?') ? '&' : '?';
    const r = await fetch(API_BASE + path + sep + '_=' + Date.now(), { signal: ctl.signal, headers: { Accept: 'application/json' } });
    if (!r.ok) throw new Error('HTTP ' + r.status);
    return (await r.json()) as T;
  } finally {
    clearTimeout(timer);
  }
}

/** Fetches, keeps a copy on the phone, and falls back to that copy when there is no connection. */
async function load<T>(key: string, path: string): Promise<Loaded<T>> {
  try {
    const data = await getJson<T>(path);
    const savedAt = Date.now();
    AsyncStorage.setItem('rh:' + key, JSON.stringify({ data, savedAt })).catch(() => {});
    return { data, cached: false, savedAt };
  } catch (e) {
    const raw = await AsyncStorage.getItem('rh:' + key).catch(() => null);
    if (raw) {
      const saved = JSON.parse(raw) as { data: T; savedAt: number };
      return { data: saved.data, cached: true, savedAt: saved.savedAt };
    }
    throw e;
  }
}

/** The copy kept on the phone, to show straight away while the new one loads. */
export async function peek<T>(key: string): Promise<Loaded<T> | null> {
  const raw = await AsyncStorage.getItem('rh:' + key).catch(() => null);
  if (!raw) return null;
  const saved = JSON.parse(raw) as { data: T; savedAt: number };
  return { data: saved.data, cached: true, savedAt: saved.savedAt };
}

export const keys = {
  events: 'events',
  event: (id: number) => 'event:' + id,
  results: (id: number, cat: string) => 'results:' + id + ':' + cat,
  startList: (id: number) => 'start:' + id,
  map: (id: number) => 'map:' + id,
};

export const api = {
  events: () => load<{ server: string; featured: number | null; events: EventCard[] }>(keys.events, 'api/fan_app.php?a=events'),
  event: (id: number) => load<{ server: string; event: EventDetails; stages: Stage[] }>(keys.event(id), 'api/fan_app.php?a=event&id=' + id),
  results: (id: number, cat: string) =>
    load<Results>(keys.results(id, cat), 'api/fan_app.php?a=results&id=' + id + '&cat=' + encodeURIComponent(cat)),
  startList: (id: number) => load<StartList>(keys.startList(id), 'api/fan_start_list.php?event_id=' + id),
  map: (id: number) => load<MapData>(keys.map(id), 'api/fan_map.php?id=' + id),
  /** Live car positions, members only; not kept on the phone. */
  cars: (id: number, token: string) => getJson<LiveCars>('api/fan_cars.php?id=' + id + '&token=' + token),
  /** Latest starts and finishes (last 30 minutes); not kept on the phone. */
  feed: (id: number) => getJson<{ server: string; items: FeedItem[] }>('api/fan_live_feed.php?event_id=' + id),
};

/** Signs this phone up for (or off) alerts for one event. */
export async function alertsSubscribe(body: {
  token: string;
  platform: string;
  event_id: number;
  cars: '*' | string[];
  topics: ('cars' | 'event')[];
}): Promise<void> {
  const r = await fetch(API_BASE + 'results_push.php?api=app_sub', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  if (!r.ok) throw new Error('HTTP ' + r.status);
}

export async function alertsUnsubscribe(token: string, eventId: number): Promise<void> {
  const r = await fetch(API_BASE + 'results_push.php?api=app_unsub', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token, event_id: eventId }),
  });
  if (!r.ok) throw new Error('HTTP ' + r.status);
}
