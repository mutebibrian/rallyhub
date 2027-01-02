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
  /** Live / provisional / official / amended, with the change history (older servers send none of these). */
  status?: 'live' | 'provisional' | 'official' | 'amended' | 'upcoming';
  status_label?: string;
  status_note?: string;
  official_at?: string | null;
  changes?: ResultChange[];
};
export type ResultChange = { id: number; car: string; driver: string; stage: string; what: 'time' | 'penalty' | string; before: string; after: string; after_official: boolean; at: string };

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
  topics: ('cars' | 'event' | 'lead' | 'news')[];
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

/* ───────────── Fan hub: feed, Follow My Driver, guide, itinerary, safety, splits, season, community ───────────── */

export type HubPost = { id: number; kind: string; label: string; title: string; body: string; pinned: boolean; comments_on: boolean; comments: number; at: string };
export type ItinStatus = 'scheduled' | 'ongoing' | 'completed' | 'delayed' | 'cancelled';
export type ItinItem = {
  id: number; kind: string; kind_label: string; title: string; starts: string; new_time: string | null; ends: string | null;
  status: ItinStatus; status_label: string; location: string; lat: number | null; lng: number | null; note: string;
};
export type Spot = {
  id: number; name: string; desc: string; lat: number | null; lng: number | null;
  parking: { lat: number | null; lng: number | null; note: string }; walk_min: number | null; walk_m: number | null;
  access: string; area: string; restricted: string; facilities: { key: string; label: string }[];
  contact: { name: string; phone: string }; stages: string[]; first_car: string; photo: string; updated: string;
};
export type Safety = {
  instructions: string[]; emergency: { role: string; name: string; phone: string }[];
  medical: { name: string; lat: number | null; lng: number | null; phone: string; note: string }[];
  control: { name: string; phone: string } | null; official: boolean;
};
export type FanPhoto = { id: number; url: string; name: string; caption: string; award: '' | 'photo' | 'fan'; at: string };
export type Hub = {
  server: string; event_id: number; posts: HubPost[]; itinerary: ItinItem[]; spots: Spot[]; safety: Safety; photos: FanPhoto[];
  split_stages: { id: number; code: string; name: string; splits: number }[];
};
export type TimelineItem = {
  id: string; kind: 'start' | 'finish' | 'retired' | 'penalty' | 'winner' | 'leader' | 'official' | 'redflag' | 'redflag_off' | 'cancelled' | 'amended' | string;
  post?: number; post_kind?: string; label?: string; car?: string; driver?: string; title: string; body?: string; at: string;
  comments?: number; comments_on?: boolean; pinned?: boolean;
};
export type Champ = { season: number; table: string; pos: number; points: number } | null;
export type CrewLive = Crew & {
  pos: number | null; total: number | null; gap: number | null;
  state: 'not_started' | 'on_stage' | 'between' | 'finished' | 'retired';
  on_stage: { code: string; since: string } | null;
  last: { code: string; name: string; time: number | null; penalty: number; pos: number | null } | null;
  next: { code: string; name: string; at: string | null } | null;
  penalties: string[]; penalty: number; out_status: string; champ: Champ;
};
export type Splits = {
  server: string; event_id: number; provisional: boolean;
  section: { id: number; code: string; name: string; km: number; day: number; finished: number } | null;
  splits: { id: number; name: string }[];
  rows: { car: string; driver: string; co_driver: string; cls: string; pos: number | null; splits: (number | null)[]; finish: number | null; status: string }[];
  fastest: ({ car: string; driver: string; t: number } | null)[];
};
export type Season = {
  server: string; season: number | null; updated: string | null;
  tables: { name: string; rows: { pos: number; name: string; car: string; points: number; events: number | null }[] }[];
  winners: { year: number; event: string; driver: string; co_driver: string; car: string }[];
  crews: { name: string; role: string; car: string; photo: string }[];
};
export type CrewProfile = {
  server: string; name: string; role: string; nat: string; car: string; team: string; bio: string; photo: string; since: number | null;
  career: { starts: number | null; wins: number | null; podiums: number | null; titles: number | null };
  in_rally_hub: { starts: number; wins: number; podiums: number; best: number | null; stage_wins?: number };
  history: { event_id: number; event: string; date: string; role: string; car: string; vehicle: string; pos: number | null; of: number; out: boolean; cls: string; stage_wins?: number }[];
  champ: Champ;
};
export type Poll = {
  id: number; kind: string; kind_label: string; question: string; open: boolean;
  options: { text: string; image: string }[]; votes: number[] | null; total: number; mine: number | null;
};
export type FanComment = { id: number; name: string; body: string; at: string };
export type HeadToHead = {
  server: string; a: string; b: string; a_ahead: number; b_ahead: number; a_stage_wins: number; b_stage_wins: number;
  events: { event_id: number; event: string; date: string; ahead: 'a' | 'b' | null;
    a: { car: string; pos: number | null; stage_wins: number }; b: { car: string; pos: number | null; stage_wins: number } }[];
};

export const hubKeys = {
  hub: (id: number) => 'hub:' + id,
  feed: (id: number) => 'feed:' + id,
  crews: (id: number) => 'crews:' + id,
  splits: (id: number, sid: number) => 'splits:' + id + ':' + sid,
  polls: (id: number) => 'polls:' + id,
  comments: (post: number) => 'comments:' + post,
  season: 'season',
  crew: (name: string) => 'crew:' + name.toLowerCase(),
  h2h: (a: string, b: string) => 'h2h:' + a.toLowerCase() + '|' + b.toLowerCase(),
};

const H = 'api/fan_hub.php?a=';
export const hub = {
  hub: (id: number) => load<Hub>(hubKeys.hub(id), H + 'hub&id=' + id),
  feed: (id: number) => load<{ server: string; items: TimelineItem[] }>(hubKeys.feed(id), H + 'feed&id=' + id),
  crews: (id: number) => load<{ server: string; crews: Record<string, CrewLive> }>(hubKeys.crews(id), H + 'crews&id=' + id),
  splits: (id: number, sid: number) => load<Splits>(hubKeys.splits(id, sid), H + 'splits&id=' + id + '&sid=' + sid),
  season: () => load<Season>(hubKeys.season, H + 'season'),
  crew: (name: string) => load<CrewProfile>(hubKeys.crew(name), H + 'crew&name=' + encodeURIComponent(name)),
  h2h: (a: string, b: string) => load<HeadToHead>(hubKeys.h2h(a, b), H + 'h2h&name=' + encodeURIComponent(a) + '&vs=' + encodeURIComponent(b)),
  comments: (post: number) => load<{ comments: FanComment[] }>(hubKeys.comments(post), H + 'comments&post=' + post),
  polls: (id: number, token: string) => load<{ polls: Poll[] }>(hubKeys.polls(id), H + 'polls&id=' + id + (token ? '&token=' + token : '')),
};

/** Fans sending something: a vote, a comment or a photo. Throws the server's message when refused. */
async function send<T>(a: string, body: BodyInit, json: boolean): Promise<T> {
  const r = await fetch(API_BASE + H + a, { method: 'POST', body, headers: json ? { 'Content-Type': 'application/json' } : undefined });
  const j = (await r.json().catch(() => ({}))) as T & { error?: string };
  if (!r.ok || j.error) throw new Error(j.error || 'HTTP ' + r.status);
  return j;
}
export const fanSend = {
  vote: (token: string, poll: number, opt: number) => send<{ ok: boolean }>('vote', JSON.stringify({ token, poll, opt }), true),
  comment: (token: string, post: number, name: string, body: string) =>
    send<{ ok: boolean; message: string }>('comment', JSON.stringify({ token, post, name, body }), true),
  photo: (token: string, event: number, name: string, caption: string, file: { uri: string; name: string; type: string } | Blob) => {
    const f = new FormData();
    f.append('token', token); f.append('event', String(event)); f.append('name', name); f.append('caption', caption);
    f.append('photo', file as unknown as Blob);
    return send<{ ok: boolean; message: string }>('photo', f, false);
  },
};

/**
 * Saves everything a fan may need for an event on the phone, in the background, as soon as it is opened
 * with a connection: event page, start list, results, map, itinerary, guide, safety and the championship.
 * Then all of it still opens at a stage with no signal.
 */
export async function saveForOffline(id: number): Promise<void> {
  const jobs: Promise<unknown>[] = [
    api.event(id), api.startList(id), api.results(id, 'All'), api.map(id), hub.hub(id), hub.crews(id), hub.feed(id), hub.season(),
  ];
  const res = await Promise.allSettled(jobs);
  const h = res[4];
  if (h.status === 'fulfilled') {
    const d = (h.value as Loaded<Hub>).data;
    if (!(h.value as Loaded<Hub>).cached) await Promise.allSettled(d.split_stages.map((x) => hub.splits(id, x.id)));
  }
}
