/** Home: the open event — poster, countdown, live feed, leaders, stages, sponsors. */
import { useCallback, useEffect, useState } from 'react';
import { Image, Linking, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, keys, type FeedItem } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useData } from '../../lib/useData';
import { clock, countdown, fmtGap, fmtTime } from '../../lib/format';
import { C, podium } from '../../components/theme';
import { Card, CarNo, Empty, Loading, Names, OfflineNote, SectionTitle, StateBadge } from '../../components/ui';

export default function Home() {
  const insets = useSafeAreaInsets();
  const { eventId, eventsError, events, refreshEvents } = useStore();
  const loadEvent = useCallback(() => api.event(eventId!), [eventId]);
  const loadResults = useCallback(() => api.results(eventId!, 'All'), [eventId]);
  const ev = useData(eventId ? keys.event(eventId) : null, eventId ? loadEvent : null);
  const state = ev.data?.event.state;
  const live = state === 'live' || state === 'today';
  const res = useData(eventId ? keys.results(eventId, 'All') : null, eventId ? loadResults : null, live ? 20000 : 0);
  const [feedHeld, setFeed] = useState<{ ev: number; items: FeedItem[] } | null>(null);
  const feed = live && feedHeld && feedHeld.ev === eventId ? feedHeld.items : [];
  const [now, setNow] = useState(0);

  useEffect(() => {
    const tick = () => setNow(Date.now());
    const first = setTimeout(tick, 0);
    const t = setInterval(tick, 1000);
    return () => { clearTimeout(first); clearInterval(t); };
  }, []);

  useEffect(() => {
    if (!eventId || !live) return;
    let alive = true;
    const get = () => api.feed(eventId).then((d) => { if (alive) setFeed({ ev: eventId, items: d.items.slice(0, 8) }); }).catch(() => {});
    get();
    const t = setInterval(get, 10000);
    return () => { alive = false; clearInterval(t); };
  }, [eventId, live]);

  if (!eventId) {
    return eventsError && !events.length
      ? <View style={[st.fill, { paddingTop: insets.top }]}><Empty icon="cloud-offline-outline" title="No connection" text="Connect to the internet to load the rally events." /></View>
      : <View style={[st.fill, { paddingTop: insets.top }]}><Loading /></View>;
  }
  const d = ev.data;
  if (!d) return <View style={[st.fill, { paddingTop: insets.top }]}>{ev.error ? <Empty icon="cloud-offline-outline" title="Can't load this event" text="Check your connection and pull down to try again." /> : <Loading />}</View>;
  const e = d.event;
  const start = e.start ? Date.parse(e.start) : NaN;
  const cd = isFinite(start) && now ? countdown(start, now) : null;
  const leaders = (res.data?.overall ?? []).filter((r) => r.pos !== null).slice(0, 3);
  const runStages = d.stages.filter((x) => !x.cancelled);
  const km = runStages.reduce((a, x) => a + x.km, 0);

  const directions = () => {
    if (!e.map_query) return;
    Linking.openURL('https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(e.map_query)).catch(() => {});
  };
  const pull = () => { refreshEvents(); ev.refresh(); res.refresh(); };

  return (
    <ScrollView style={st.fill} contentContainerStyle={{ paddingBottom: 30 }}
      refreshControl={<RefreshControl refreshing={ev.refreshing} onRefresh={pull} tintColor="#fff" colors={[C.red]} />}>
      <View style={[st.hero, { paddingTop: insets.top + 12 }]}>
        <View style={st.brand}>
          <Image source={require('../../../assets/icon.png')} style={st.logo} />
          <Text style={st.brandTxt}>Rally Hub</Text>
          <View style={{ flex: 1 }} />
          <Pressable onPress={() => router.navigate('/events')} hitSlop={10} accessibilityRole="button" accessibilityLabel="Change event" style={st.switch}>
            <Ionicons name="swap-horizontal" size={16} color="#fff" />
            <Text style={st.switchTxt}>Events</Text>
          </Pressable>
        </View>
        <StateBadge state={e.state} />
        <Text style={st.title}>{e.name}</Text>
        {e.tagline ? <Text style={st.tagline}>{e.tagline}</Text> : null}
        <View style={st.facts}>
          <Fact icon="calendar-outline" text={e.date_text} />
          {e.venue ? <Fact icon="location-outline" text={e.venue} /> : null}
          {e.round ? <Fact icon="ribbon-outline" text={`${e.round} · ${e.championship}`} /> : null}
        </View>
        {e.poster ? <Poster uri={e.poster} label={`${e.name} poster`} /> : null}
      </View>

      {ev.cached ? <OfflineNote savedAt={ev.savedAt} /> : null}

      <View style={st.body}>
        {cd && !cd.over && e.state !== 'finished' ? (
          <Card style={st.count}>
            <Text style={st.countHead}>STARTS IN</Text>
            <View style={st.countRow}>
              {[['days', cd.days], ['hours', cd.hours], ['min', cd.mins], ['sec', cd.secs]].map(([l, v]) => (
                <View key={String(l)} style={st.countBox}>
                  <Text style={st.countNum}>{String(v).padStart(2, '0')}</Text>
                  <Text style={st.countLbl}>{l}</Text>
                </View>
              ))}
            </View>
          </Card>
        ) : null}

        {e.notice ? (
          <View style={st.notice}>
            <Ionicons name="flag" size={18} color={C.red} />
            <Text style={st.noticeTxt}>{e.notice}</Text>
          </View>
        ) : null}

        <View style={st.grid}>
          <Tile icon="list" color="#E10600" title="Start list" text="Crews and start times" onPress={() => router.navigate('/start-list')} />
          <Tile icon="trophy" color="#0F172A" title="Results" text={e.state === 'finished' ? 'Final times' : 'Live stage times'} onPress={() => router.navigate('/results')} />
          <Tile icon="navigate" color="#16A34A" title="Directions" text={e.venue || 'Open in Maps'} onPress={directions} />
          <Tile icon="notifications" color="#D97706" title="Alerts" text="Starts, finishes, leaders" onPress={() => router.navigate('/alerts')} />
        </View>

        {live && feed.length ? (
          <>
            <SectionTitle right={<View style={st.liveDot} />}>Live on stage</SectionTitle>
            <Card style={{ paddingVertical: 4 }}>
              {feed.map((f, i) => (
                <View key={f.id} style={[st.feedRow, i > 0 && st.rowLine]}>
                  <Text style={st.feedClock}>{clock(f.at)}</Text>
                  <CarNo n={f.car} />
                  <View style={{ flex: 1 }}>
                    <Text style={st.feedTxt} numberOfLines={1}>{f.driver || 'Car ' + f.car}</Text>
                    <Text style={st.feedSub}>{f.kind === 'start' ? `Started ${f.code}` : f.kind === 'dnf' ? `Did not finish ${f.code}` : `Finished ${f.code}`}</Text>
                  </View>
                  {f.kind === 'finish' && f.time ? <Text style={st.feedTime}>{fmtTime(f.time)}</Text> : null}
                  {f.kind === 'start' ? <Ionicons name="play-circle" size={20} color={C.green} /> : null}
                  {f.kind === 'dnf' ? <Ionicons name="close-circle" size={20} color={C.red} /> : null}
                </View>
              ))}
            </Card>
          </>
        ) : null}

        {leaders.length ? (
          <>
            <SectionTitle right={<Pressable onPress={() => router.navigate({ pathname: '/results', params: { stage: 'overall' } })} hitSlop={8}><Text style={st.link}>Full results ›</Text></Pressable>}>
              {e.state === 'finished' ? 'Podium' : 'Leaders'}
            </SectionTitle>
            <Card style={{ paddingVertical: 4 }}>
              {leaders.map((r, i) => (
                <Pressable key={r.car} onPress={() => router.push({ pathname: '/crew/[car]', params: { car: r.car } })} style={[st.leadRow, i > 0 && st.rowLine]}>
                  <View style={[st.medal, { backgroundColor: podium(r.pos) ?? C.line }]}><Text style={st.medalTxt}>{r.pos}</Text></View>
                  <CarNo n={r.car} />
                  <Names driver={r.driver} co={r.co_driver} nat={r.nat} />
                  <View style={{ alignItems: 'flex-end' }}>
                    <Text style={st.leadTime}>{fmtTime(r.total)}</Text>
                    {r.gap ? <Text style={st.leadGap}>{fmtGap(r.gap)}</Text> : null}
                  </View>
                </Pressable>
              ))}
            </Card>
          </>
        ) : null}

        {d.stages.length ? (
          <>
            <SectionTitle right={<Text style={st.meta}>{runStages.length} stages · {km.toFixed(2)} km</Text>}>Stages</SectionTitle>
            <Card style={{ paddingVertical: 4 }}>
              {d.stages.map((x, i) => (
                <Pressable key={x.id} disabled={x.cancelled} onPress={() => router.navigate({ pathname: '/results', params: { stage: String(x.id) } })} style={[st.stageRow, i > 0 && st.rowLine]}>
                  <Text style={[st.stageCode, x.cancelled && st.strike]}>{x.code}</Text>
                  <Text style={[st.stageName, x.cancelled && st.strike]} numberOfLines={1}>{x.name}</Text>
                  {x.cancelled ? <Text style={st.cancel}>CANCELLED</Text> : <Text style={st.meta}>{x.km ? x.km.toFixed(2) + ' km' : ''}</Text>}
                  {!x.cancelled ? <Ionicons name="chevron-forward" size={16} color={C.faint} /> : null}
                </Pressable>
              ))}
            </Card>
          </>
        ) : null}

        {e.about || e.organiser ? (
          <>
            <SectionTitle>About</SectionTitle>
            <Card>
              {e.about ? <Text style={st.about}>{e.about}</Text> : null}
              {e.organiser ? (
                <View style={st.org}>
                  <Ionicons name="shield-checkmark" size={18} color={C.red} />
                  <View style={{ flex: 1 }}>
                    <Text style={st.orgSmall}>Organised under</Text>
                    <Text style={st.orgName}>{e.organiser}</Text>
                  </View>
                </View>
              ) : null}
            </Card>
          </>
        ) : null}

        {e.sponsors.length ? (
          <>
            <SectionTitle>Event sponsors</SectionTitle>
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 10 }}>
              {e.sponsors.map((sp) => (
                <View key={sp.name} style={st.sponsor}>
                  <Image source={{ uri: sp.logo }} style={st.sponsorImg} resizeMode="contain" accessibilityLabel={sp.name} />
                </View>
              ))}
            </ScrollView>
          </>
        ) : null}

        <Text style={st.footer}>Rally Hub · live rally timing and results</Text>
      </View>
    </ScrollView>
  );
}

/** The event poster at its own shape. */
function Poster({ uri, label }: { uri: string; label: string }) {
  const [ratio, setRatio] = useState(0.8);
  useEffect(() => { Image.getSize(uri, (w, h) => h && setRatio(w / h), () => {}); }, [uri]);
  return <Image source={{ uri }} style={[st.poster, { aspectRatio: ratio }]} resizeMode="cover" accessibilityLabel={label} />;
}

function Fact({ icon, text }: { icon: keyof typeof Ionicons.glyphMap; text: string }) {
  return (
    <View style={st.fact}>
      <Ionicons name={icon} size={15} color="#FCA5A5" />
      <Text style={st.factTxt}>{text}</Text>
    </View>
  );
}

function Tile({ icon, color, title, text, onPress }: { icon: keyof typeof Ionicons.glyphMap; color: string; title: string; text: string; onPress: () => void }) {
  return (
    <Pressable onPress={onPress} accessibilityRole="button" style={({ pressed }) => [st.tile, pressed && { opacity: 0.8 }]}>
      <View style={[st.tileIcon, { backgroundColor: color }]}><Ionicons name={icon} size={20} color="#fff" /></View>
      <Text style={st.tileTitle}>{title}</Text>
      <Text style={st.tileTxt} numberOfLines={2}>{text}</Text>
    </Pressable>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  hero: { backgroundColor: C.dark, paddingHorizontal: 18, paddingBottom: 20, borderBottomLeftRadius: 26, borderBottomRightRadius: 26 },
  brand: { flexDirection: 'row', alignItems: 'center', gap: 8, marginBottom: 16 },
  logo: { width: 30, height: 30, borderRadius: 8, backgroundColor: '#fff' },
  brandTxt: { color: '#fff', fontWeight: '900', fontSize: 17, letterSpacing: 0.2 },
  switch: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: C.dark2, paddingHorizontal: 11, paddingVertical: 7, borderRadius: 999 },
  switchTxt: { color: '#fff', fontWeight: '700', fontSize: 13 },
  title: { color: '#fff', fontSize: 26, fontWeight: '900', letterSpacing: -0.4, marginTop: 10, lineHeight: 31 },
  tagline: { color: '#FCA5A5', fontStyle: 'italic', fontWeight: '700', marginTop: 4 },
  facts: { marginTop: 12, gap: 6 },
  fact: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  factTxt: { color: '#D5DAE3', fontSize: 14, fontWeight: '600', flex: 1 },
  poster: { width: '100%', borderRadius: 16, marginTop: 16, backgroundColor: C.dark2 },
  body: { paddingHorizontal: 14 },
  count: { marginTop: 14, backgroundColor: C.red, borderColor: C.red, alignItems: 'center' },
  countHead: { color: '#FEE2E2', fontWeight: '800', letterSpacing: 2.5, fontSize: 12 },
  countRow: { flexDirection: 'row', gap: 10, marginTop: 10 },
  countBox: { backgroundColor: 'rgba(0,0,0,0.22)', borderRadius: 12, paddingVertical: 8, width: 66, alignItems: 'center' },
  countNum: { color: '#fff', fontSize: 26, fontWeight: '900', fontVariant: ['tabular-nums'] },
  countLbl: { color: '#FEE2E2', fontSize: 11, fontWeight: '700', textTransform: 'uppercase' },
  notice: { flexDirection: 'row', gap: 10, backgroundColor: C.redSoft, borderRadius: 14, padding: 12, marginTop: 14, alignItems: 'flex-start' },
  noticeTxt: { flex: 1, color: '#7F1D1D', fontWeight: '600', lineHeight: 20 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 14 },
  tile: { width: '48.5%', flexGrow: 1, backgroundColor: C.card, borderRadius: 16, padding: 14, borderWidth: StyleSheet.hairlineWidth, borderColor: C.line },
  tileIcon: { width: 38, height: 38, borderRadius: 11, alignItems: 'center', justifyContent: 'center', marginBottom: 10 },
  tileTitle: { fontSize: 16, fontWeight: '800', color: C.ink },
  tileTxt: { fontSize: 12.5, color: C.mute, marginTop: 2 },
  liveDot: { width: 10, height: 10, borderRadius: 5, backgroundColor: C.red },
  feedRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 10 },
  rowLine: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  feedClock: { width: 40, color: C.mute, fontWeight: '700', fontSize: 12, fontVariant: ['tabular-nums'] },
  feedTxt: { fontWeight: '700', color: C.ink, fontSize: 14 },
  feedSub: { color: C.mute, fontSize: 12, marginTop: 1 },
  feedTime: { fontWeight: '800', color: C.ink, fontVariant: ['tabular-nums'] },
  link: { color: C.red, fontWeight: '800', fontSize: 13 },
  leadRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 11 },
  medal: { width: 26, height: 26, borderRadius: 13, alignItems: 'center', justifyContent: 'center' },
  medalTxt: { color: '#fff', fontWeight: '900', fontSize: 13 },
  leadTime: { fontWeight: '800', color: C.ink, fontVariant: ['tabular-nums'], fontSize: 15 },
  leadGap: { color: C.mute, fontSize: 12, fontVariant: ['tabular-nums'], marginTop: 1 },
  meta: { color: C.mute, fontSize: 12.5, fontWeight: '600' },
  stageRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 12 },
  stageCode: { fontWeight: '900', color: C.red, width: 48 },
  stageName: { flex: 1, color: C.ink, fontWeight: '600' },
  strike: { color: C.faint, textDecorationLine: 'line-through' },
  cancel: { fontSize: 10, fontWeight: '800', color: C.red, letterSpacing: 0.8 },
  about: { color: C.mute, lineHeight: 21, fontSize: 14 },
  org: { flexDirection: 'row', alignItems: 'center', gap: 10, marginTop: 12, backgroundColor: C.bg, borderRadius: 12, padding: 10 },
  orgSmall: { fontSize: 11, color: C.mute },
  orgName: { fontSize: 14, fontWeight: '800', color: C.ink },
  sponsor: { width: 120, height: 64, borderRadius: 12, backgroundColor: '#fff', borderWidth: StyleSheet.hairlineWidth, borderColor: C.line, padding: 8 },
  sponsorImg: { width: '100%', height: '100%' },
  footer: { textAlign: 'center', color: C.faint, fontSize: 12, marginTop: 26 },
});
