/** Home: the open event — poster, countdown, live feed, leaders, stages, sponsors. */
import { useCallback, useEffect, useState } from 'react';
import { Image, Linking, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';
import { LinearGradient } from 'expo-linear-gradient';
import { api, hub, keys, type CrewLive, type FeedItem, type OverallRow } from '../../lib/api';
import { useMember } from '../../lib/member';
import { useStore } from '../../lib/store';
import { useData } from '../../lib/useData';
import { clock, countdown, fmtGap, fmtTime } from '../../lib/format';
import { C, F, podium, shadow } from '../../components/theme';
import { Card, CarNo, Empty, Loading, Names, OfflineNote, SectionTitle, StateBadge } from '../../components/ui';
import { CrewLiveCard, useHub, when } from '../../components/hub';

export default function Home() {
  const insets = useSafeAreaInsets();
  const { eventId, eventsError, events, refreshEvents, following } = useStore();
  const m = useMember();
  const loadEvent = useCallback(() => api.event(eventId!), [eventId]);
  const loadResults = useCallback(() => api.results(eventId!, 'All'), [eventId]);
  const ev = useData(eventId ? keys.event(eventId) : null, eventId ? loadEvent : null);
  const state = ev.data?.event.state;
  const live = state === 'live' || state === 'today';
  const res = useData(eventId ? keys.results(eventId, 'All') : null, eventId ? loadResults : null, live ? 20000 : 0);
  const [feedHeld, setFeed] = useState<{ ev: number; items: FeedItem[] } | null>(null);
  const feed = live && feedHeld && feedHeld.ev === eventId ? feedHeld.items : [];
  const [now, setNow] = useState(0);
  const hd = useHub(eventId, live ? 30000 : 0);
  const [crewsHeld, setCrews] = useState<{ ev: number; list: Record<string, CrewLive> } | null>(null);
  const followKey = following.join(',');
  const mine = crewsHeld && crewsHeld.ev === eventId ? following.map((c) => crewsHeld.list[c]).filter((c): c is CrewLive => !!c) : [];

  useEffect(() => {
    if (!eventId || !m.isMember || !followKey) return;
    let alive = true;
    const get = () => hub.crews(eventId).then((d) => { if (alive) setCrews({ ev: eventId, list: d.data.crews }); }).catch(() => {});
    get();
    const t = live ? setInterval(get, 20000) : undefined;
    return () => { alive = false; if (t) clearInterval(t); };
  }, [eventId, m.isMember, followKey, live]);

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
  const pull = () => { refreshEvents(); ev.refresh(); res.refresh(); hd.refresh(); };
  const news = (hd.data?.posts ?? []).slice(0, 1)[0];

  const podiumRows = e.state === 'finished' ? leaders : [];
  const seeLive = m.isMember || e.state === 'finished';
  const joinCta = () => router.push(m.trialUsed ? '/plans' : '/welcome');

  return (
    <ScrollView style={st.fill} contentContainerStyle={{ paddingBottom: 34 }}
      refreshControl={<RefreshControl refreshing={ev.refreshing} onRefresh={pull} colors={[C.red]} />}>
      <View style={[st.brand, { paddingTop: insets.top + 10 }]}>
        <Image source={require('../../../assets/icon.png')} style={st.logo} />
        <View style={{ flex: 1 }}>
          <Text style={st.brandTxt}>Rally <Text style={{ color: C.red }}>Hub</Text></Text>
          <Text style={st.brandSub}>Live rally timing & results</Text>
        </View>
        <Pressable onPress={() => router.navigate('/events')} hitSlop={10} accessibilityRole="button" accessibilityLabel="Change event" style={st.switch}>
          <Ionicons name="swap-horizontal" size={16} color={C.red} />
          <Text style={st.switchTxt}>Events</Text>
        </Pressable>
      </View>

      {ev.cached ? <OfflineNote savedAt={ev.savedAt} /> : null}

      <View style={st.body}>
        <LinearGradient colors={[C.red, C.redDeep]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={st.hero}>
          <View style={st.heroStripe} />
          <StateBadge state={e.state} onDark />
          <Text style={st.title}>{e.name}</Text>
          {e.tagline ? <Text style={st.tagline}>{e.tagline}</Text> : null}
          <View style={st.facts}>
            <Fact icon="calendar" text={e.date_text} />
            {e.venue ? <Fact icon="location" text={e.venue} /> : null}
            {e.round ? <Fact icon="ribbon" text={`${e.round} · ${e.championship}`} /> : null}
          </View>
          {cd && !cd.over && e.state !== 'finished' ? (
            <View style={st.countRow}>
              {[['days', cd.days], ['hrs', cd.hours], ['min', cd.mins], ['sec', cd.secs]].map(([l, v]) => (
                <View key={String(l)} style={st.countBox}>
                  <Text style={st.countNum}>{String(v).padStart(2, '0')}</Text>
                  <Text style={st.countLbl}>{l}</Text>
                </View>
              ))}
            </View>
          ) : null}
          {e.state === 'finished' ? (
            <Pressable onPress={() => router.navigate({ pathname: '/results', params: { stage: 'overall' } })} style={st.heroBtn} accessibilityRole="button">
              <Ionicons name="trophy" size={16} color={C.red} />
              <Text style={st.heroBtnTxt}>See the final results</Text>
            </Pressable>
          ) : null}
        </LinearGradient>

        <MemberBanner onJoin={joinCta} />

        {e.notice ? (
          <View style={st.notice}>
            <Ionicons name="information-circle" size={20} color={C.red} />
            <Text style={st.noticeTxt}>{e.notice}</Text>
          </View>
        ) : null}

        {news ? (
          <Pressable onPress={() => router.push({ pathname: '/post/[id]', params: { id: String(news.id) } })} style={st.news} accessibilityRole="button">
            <View style={st.newsIcon}><Ionicons name={['closure', 'cancel', 'safety'].includes(news.kind) ? 'warning' : 'megaphone'} size={16} color="#fff" /></View>
            <View style={{ flex: 1 }}>
              <Text style={st.newsLbl}>{news.label.toUpperCase()} · {when(news.at)}</Text>
              <Text style={st.newsTitle} numberOfLines={2}>{news.title}</Text>
            </View>
            <Ionicons name="chevron-forward" size={18} color={C.faint} />
          </Pressable>
        ) : null}

        {m.isMember && e.state !== 'upcoming' ? (
          <>
            <SectionTitle right={<Text style={st.more} onPress={() => router.navigate('/start-list')}>{following.length ? 'Edit' : 'Choose'}</Text>}>My crews</SectionTitle>
            {following.length ? (mine.length ? (
              <View style={{ gap: 10 }}>{mine.map((c) => <CrewLiveCard key={c.car} c={c} compact={mine.length > 2} />)}</View>
            ) : <Card><Text style={st.muted}>Loading your crews…</Text></Card>) : (
              <Pressable onPress={() => router.navigate('/start-list')} style={st.followHint}>
                <Ionicons name="star" size={20} color={C.gold} />
                <Text style={st.followTxt}>Follow your favourite crews with the ★ on the start list. Their position, last stage time and what’s next show here.</Text>
              </Pressable>
            )}
          </>
        ) : null}

        <View style={st.grid}>
          <Tile icon="list" color="#4F46E5" title="Start list" text="Crews and start times" lock={!m.isMember} onPress={() => router.navigate('/start-list')} />
          <Tile icon="trophy" color="#D97706" title="Results" text={e.state === 'finished' ? 'Final times' : 'Live stage times'} lock={!seeLive} onPress={() => router.navigate('/results')} />
          <Tile icon="map" color="#E10600" title="Live map" text={live ? 'Every car, live' : 'Stage roads'} lock={!m.isMember} onPress={() => router.navigate('/map')} />
          <Tile icon="eye" color="#16A34A" title="Spectator guide" text="Where to watch, parking" lock={!m.isMember} onPress={() => router.push('/guide')} />
          <Tile icon="calendar" color="#0E7490" title="Itinerary" text="Stages and ceremonies" onPress={() => router.push('/itinerary')} />
          <Tile icon="stopwatch" color="#BE123C" title="Split times" text="Fastest at every split" lock={!m.isMember} onPress={() => router.push('/splits')} />
          <Tile icon="git-compare" color="#DB2777" title="Compare crews" text="Two crews side by side" lock={!m.isMember} onPress={() => router.push('/compare')} />
          <Tile icon="podium" color="#A16207" title="Championship" text="Standings and winners" onPress={() => router.push('/season')} />
          <Tile icon="people" color="#EA580C" title="Fan zone" text="Polls and photos" onPress={() => router.push('/community')} />
          <Tile icon="medkit" color="#DC2626" title="Safety" text="Emergency contacts" onPress={() => router.push('/safety')} />
          <Tile icon="navigate" color="#0891B2" title="Directions" text={e.venue || 'Open in Maps'} onPress={directions} />
          <Tile icon="notifications" color="#DB2777" title="Alerts" text="Starts, finishes, leaders" lock={!m.isMember} onPress={() => router.navigate('/alerts')} />
          <Tile icon="card" color="#7C3AED" title="Supporter card" text="QR card, partner offers" lock={!m.isMember} onPress={() => router.push('/card')} />
          <Tile icon="star" color="#CA8A04" title="Fan packages" text={m.isMember && !m.onTrial ? 'Your package' : 'Plans and prices'} onPress={() => router.push('/plans')} />
        </View>

        {live && feed.length && m.isMember ? (
          <>
            <SectionTitle right={<View style={st.livePill}><View style={st.liveDot} /><Text style={st.livePillTxt}>LIVE</Text></View>}>Live on stage</SectionTitle>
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
                  {f.kind === 'start' ? <Ionicons name="play-circle" size={22} color={C.green} /> : null}
                  {f.kind === 'dnf' ? <Ionicons name="close-circle" size={22} color={C.red} /> : null}
                </View>
              ))}
            </Card>
          </>
        ) : null}

        {podiumRows.length ? (
          <>
            <SectionTitle right={<Pressable onPress={() => router.navigate({ pathname: '/results', params: { stage: 'overall' } })} hitSlop={8}><Text style={st.link}>Full results ›</Text></Pressable>}>Podium</SectionTitle>
            <Podium rows={podiumRows} />
          </>
        ) : leaders.length && seeLive ? (
          <>
            <SectionTitle right={<Pressable onPress={() => router.navigate({ pathname: '/results', params: { stage: 'overall' } })} hitSlop={8}><Text style={st.link}>Full results ›</Text></Pressable>}>Leaders</SectionTitle>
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

        {e.poster ? (
          <>
            <SectionTitle>Event poster</SectionTitle>
            <Poster uri={e.poster} label={`${e.name} poster`} />
          </>
        ) : null}

        {d.stages.length ? (
          <>
            <SectionTitle right={<Text style={st.meta}>{runStages.length} stages · {km.toFixed(2)} km</Text>}>Stages</SectionTitle>
            <Card style={{ paddingVertical: 4 }}>
              {d.stages.map((x, i) => (
                <Pressable key={x.id} disabled={x.cancelled} onPress={() => router.navigate({ pathname: '/results', params: { stage: String(x.id) } })} style={[st.stageRow, i > 0 && st.rowLine]}>
                  <View style={[st.stageCode, x.cancelled && { backgroundColor: C.bg }]}><Text style={[st.stageCodeTxt, x.cancelled && { color: C.faint }]}>{x.code}</Text></View>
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
                  <Ionicons name="shield-checkmark" size={20} color={C.red} />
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
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 10, paddingBottom: 6 }}>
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

/** Free trial / package banner under the event. */
function MemberBanner({ onJoin }: { onJoin: () => void }) {
  const m = useMember();
  if (!m.ready) return null;
  if (m.isMember) {
    const name = m.plans?.plans[m.active!.plan]?.name ?? 'Fan package';
    return (
      <Pressable onPress={() => router.push('/card')} style={st.member} accessibilityRole="button">
        <View style={[st.memberIcon, { backgroundColor: m.onTrial ? C.amberSoft : C.greenSoft }]}>
          <Ionicons name={m.onTrial ? 'hourglass' : 'shield-checkmark'} size={20} color={m.onTrial ? C.amber : C.green} />
        </View>
        <View style={{ flex: 1 }}>
          <Text style={st.memberTitle}>{m.onTrial ? `Free trial · ${m.daysLeft} day${m.daysLeft === 1 ? '' : 's'} left` : `${name} is on`}</Text>
          <Text style={st.memberTxt}>{m.onTrial ? 'Tap for your supporter card · upgrade before it ends.' : `${m.daysLeft} day${m.daysLeft === 1 ? '' : 's'} left · tap for your supporter card`}</Text>
        </View>
        {m.onTrial ? <Text style={st.upgrade} onPress={() => router.push('/plans')}>Upgrade</Text> : <View style={st.cardPill}><Ionicons name="card" size={14} color={C.red} /><Text style={st.cardPillTxt}>My card</Text></View>}
      </Pressable>
    );
  }
  const days = m.plans?.trial_days ?? 10;
  return (
    <Pressable onPress={onJoin} accessibilityRole="button">
      <LinearGradient colors={['#1F2937', '#0F172A']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={st.join}>
        <View style={st.joinIcon}><Ionicons name={m.trialUsed ? 'star' : 'gift'} size={22} color="#fff" /></View>
        <View style={{ flex: 1 }}>
          <Text style={st.joinTitle}>{m.trialUsed ? 'Get a fan package' : `Try it free for ${days} days`}</Text>
          <Text style={st.joinTxt}>{m.trialUsed ? 'Live results, start list and alerts at every rally.' : 'Live results, start list and alerts. No payment.'}</Text>
        </View>
        <Ionicons name="arrow-forward-circle" size={30} color={C.red2} />
      </LinearGradient>
    </Pressable>
  );
}

/** Top three, as a podium: 2nd, 1st, 3rd. */
function Podium({ rows }: { rows: OverallRow[] }) {
  const order = [rows[1], rows[0], rows[2]].filter(Boolean) as OverallRow[];
  return (
    <View style={st.podium}>
      {order.map((r) => {
        const first = r.pos === 1;
        return (
          <Pressable key={r.car} onPress={() => router.push({ pathname: '/crew/[car]', params: { car: r.car } })} style={[st.pod, first && st.podFirst]}>
            <View style={[st.podMedal, { backgroundColor: podium(r.pos) ?? C.line }]}>
              {first ? <Ionicons name="trophy" size={16} color="#fff" /> : <Text style={st.podMedalTxt}>{r.pos}</Text>}
            </View>
            <CarNo n={r.car} big={first} />
            <Text style={st.podName} numberOfLines={2}>{r.driver}</Text>
            <Text style={st.podTime}>{fmtTime(r.total)}</Text>
            <Text style={st.podGap}>{r.gap ? fmtGap(r.gap) : 'Winner'}</Text>
            <View style={[st.podBase, { height: first ? 14 : r.pos === 2 ? 9 : 5, backgroundColor: podium(r.pos) ?? C.line }]} />
          </Pressable>
        );
      })}
    </View>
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
      <Ionicons name={icon} size={15} color="#FFD3CF" />
      <Text style={st.factTxt}>{text}</Text>
    </View>
  );
}

function Tile({ icon, color, title, text, onPress, lock }: { icon: keyof typeof Ionicons.glyphMap; color: string; title: string; text: string; onPress: () => void; lock?: boolean }) {
  return (
    <Pressable onPress={onPress} accessibilityRole="button" style={({ pressed }) => [st.tile, pressed && { opacity: 0.85 }]}>
      <View style={st.tileTop}>
        <View style={[st.tileIcon, { backgroundColor: color + '18' }]}><Ionicons name={icon} size={21} color={color} /></View>
        {lock ? <Ionicons name="lock-closed" size={14} color={C.faint} /> : <Ionicons name="chevron-forward" size={16} color={C.faint} />}
      </View>
      <Text style={st.tileTitle}>{title}</Text>
      <Text style={st.tileTxt} numberOfLines={2}>{text}</Text>
    </Pressable>
  );
}

const st = StyleSheet.create({
  news: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: C.card, borderRadius: 16, padding: 12, marginTop: 12, borderLeftWidth: 4, borderLeftColor: C.red, ...shadow },
  newsIcon: { width: 32, height: 32, borderRadius: 10, backgroundColor: C.red, alignItems: 'center', justifyContent: 'center' },
  newsLbl: { fontFamily: F.heavy, fontSize: 10.5, color: C.red, letterSpacing: 0.8 },
  newsTitle: { fontFamily: F.heavy, fontSize: 14.5, color: C.ink, marginTop: 2 },
  more: { fontFamily: F.bold, fontSize: 13, color: C.red },
  muted: { fontFamily: F.regular, fontSize: 13, color: C.mute },
  followHint: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#FFFBEB', borderRadius: 16, padding: 14, borderWidth: 1, borderColor: '#FDE68A' },
  followTxt: { flex: 1, fontFamily: F.semi, fontSize: 13, color: '#78350F', lineHeight: 18 },
  cardPill: { flexDirection: 'row', alignItems: 'center', gap: 4, backgroundColor: C.redSoft, paddingHorizontal: 9, paddingVertical: 5, borderRadius: 8 },
  cardPillTxt: { fontFamily: F.bold, fontSize: 12, color: C.red },
  fill: { flex: 1, backgroundColor: C.bg },
  brand: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 16, paddingBottom: 12, backgroundColor: C.card },
  logo: { width: 40, height: 40, borderRadius: 11 },
  brandTxt: { color: C.ink, fontFamily: F.black, fontSize: 20, letterSpacing: -0.4 },
  brandSub: { color: C.mute, fontFamily: F.semi, fontSize: 12 },
  switch: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: C.redSoft, paddingHorizontal: 12, paddingVertical: 8, borderRadius: 999 },
  switchTxt: { color: C.red, fontFamily: F.heavy, fontSize: 13 },
  body: { paddingHorizontal: 14 },
  hero: { borderRadius: 24, padding: 18, marginTop: 14, overflow: 'hidden', ...shadow },
  heroStripe: { position: 'absolute', right: -40, top: -30, width: 160, height: 160, borderRadius: 80, backgroundColor: 'rgba(255,255,255,0.08)' },
  title: { color: '#fff', fontSize: 25, fontFamily: F.black, letterSpacing: -0.5, marginTop: 10, lineHeight: 30 },
  tagline: { color: '#FFE1DE', fontFamily: F.semi, fontStyle: 'italic', marginTop: 3, fontSize: 14 },
  facts: { marginTop: 12, gap: 7 },
  fact: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  factTxt: { color: '#fff', fontSize: 14, fontFamily: F.semi, flex: 1 },
  heroBtn: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: '#fff', alignSelf: 'flex-start', paddingHorizontal: 14, paddingVertical: 10, borderRadius: 12, marginTop: 16 },
  heroBtnTxt: { color: C.red, fontFamily: F.heavy, fontSize: 14 },
  countRow: { flexDirection: 'row', gap: 8, marginTop: 16 },
  countBox: { flex: 1, backgroundColor: 'rgba(255,255,255,0.16)', borderRadius: 12, paddingVertical: 8, alignItems: 'center' },
  countNum: { color: '#fff', fontSize: 24, fontFamily: F.black, fontVariant: ['tabular-nums'] },
  countLbl: { color: '#FFE1DE', fontSize: 11, fontFamily: F.bold, textTransform: 'uppercase' },
  member: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: C.card, borderRadius: 18, padding: 14, marginTop: 12, ...shadow },
  memberIcon: { width: 42, height: 42, borderRadius: 21, alignItems: 'center', justifyContent: 'center' },
  memberTitle: { fontFamily: F.heavy, fontSize: 15, color: C.ink },
  memberTxt: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 1 },
  upgrade: { fontFamily: F.heavy, color: '#fff', backgroundColor: C.red, paddingHorizontal: 12, paddingVertical: 7, borderRadius: 10, overflow: 'hidden', fontSize: 13 },
  join: { flexDirection: 'row', alignItems: 'center', gap: 12, borderRadius: 18, padding: 16, marginTop: 12 },
  joinIcon: { width: 44, height: 44, borderRadius: 22, backgroundColor: C.red, alignItems: 'center', justifyContent: 'center' },
  joinTitle: { fontFamily: F.heavy, fontSize: 16, color: '#fff' },
  joinTxt: { fontFamily: F.regular, fontSize: 12.5, color: '#CBD5E1', marginTop: 2 },
  notice: { flexDirection: 'row', gap: 10, backgroundColor: C.card, borderLeftWidth: 4, borderLeftColor: C.red, borderRadius: 14, padding: 12, marginTop: 12, alignItems: 'flex-start', ...shadow },
  noticeTxt: { flex: 1, color: C.ink2, fontFamily: F.medium, lineHeight: 20, fontSize: 14 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10, marginTop: 14 },
  tile: { width: '48%', flexGrow: 1, backgroundColor: C.card, borderRadius: 18, padding: 14, ...shadow },
  tileTop: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start', marginBottom: 10 },
  tileIcon: { width: 42, height: 42, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  tileTitle: { fontSize: 16, fontFamily: F.heavy, color: C.ink },
  tileTxt: { fontSize: 12.5, fontFamily: F.regular, color: C.mute, marginTop: 2 },
  livePill: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: C.red, borderRadius: 999, paddingHorizontal: 9, paddingVertical: 3 },
  liveDot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#fff' },
  livePillTxt: { color: '#fff', fontFamily: F.heavy, fontSize: 11, letterSpacing: 1 },
  feedRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 10 },
  rowLine: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  feedClock: { width: 42, color: C.mute, fontFamily: F.bold, fontSize: 12, fontVariant: ['tabular-nums'] },
  feedTxt: { fontFamily: F.bold, color: C.ink, fontSize: 14 },
  feedSub: { fontFamily: F.regular, color: C.mute, fontSize: 12, marginTop: 1 },
  feedTime: { fontFamily: F.heavy, color: C.ink, fontVariant: ['tabular-nums'] },
  link: { color: C.red, fontFamily: F.heavy, fontSize: 13 },
  leadRow: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 11 },
  medal: { width: 28, height: 28, borderRadius: 14, alignItems: 'center', justifyContent: 'center' },
  medalTxt: { color: '#fff', fontFamily: F.black, fontSize: 13 },
  leadTime: { fontFamily: F.heavy, color: C.ink, fontVariant: ['tabular-nums'], fontSize: 15 },
  leadGap: { fontFamily: F.medium, color: C.mute, fontSize: 12, fontVariant: ['tabular-nums'], marginTop: 1 },
  podium: { flexDirection: 'row', gap: 8, alignItems: 'flex-end' },
  pod: { flex: 1, backgroundColor: C.card, borderRadius: 18, paddingTop: 14, alignItems: 'center', gap: 6, overflow: 'hidden', ...shadow },
  podFirst: { paddingTop: 18, borderWidth: 2, borderColor: C.gold },
  podMedal: { width: 30, height: 30, borderRadius: 15, alignItems: 'center', justifyContent: 'center' },
  podMedalTxt: { color: '#fff', fontFamily: F.black, fontSize: 14 },
  podName: { fontFamily: F.bold, fontSize: 13, color: C.ink, textAlign: 'center', paddingHorizontal: 6, minHeight: 34 },
  podTime: { fontFamily: F.black, fontSize: 15, color: C.ink, fontVariant: ['tabular-nums'] },
  podGap: { fontFamily: F.semi, fontSize: 11.5, color: C.mute, marginBottom: 10 },
  podBase: { alignSelf: 'stretch' },
  meta: { color: C.mute, fontSize: 12.5, fontFamily: F.semi },
  stageRow: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 11 },
  stageCode: { backgroundColor: C.redSoft, borderRadius: 8, paddingHorizontal: 8, paddingVertical: 4, minWidth: 52, alignItems: 'center' },
  stageCodeTxt: { fontFamily: F.black, color: C.red, fontSize: 13 },
  stageName: { flex: 1, color: C.ink, fontFamily: F.semi, fontSize: 14 },
  strike: { color: C.faint, textDecorationLine: 'line-through' },
  cancel: { fontSize: 10, fontFamily: F.heavy, color: C.red, letterSpacing: 0.8 },
  about: { color: C.ink2, fontFamily: F.regular, lineHeight: 21, fontSize: 14 },
  org: { flexDirection: 'row', alignItems: 'center', gap: 10, marginTop: 12, backgroundColor: C.bg, borderRadius: 12, padding: 12 },
  orgSmall: { fontSize: 11, fontFamily: F.medium, color: C.mute },
  orgName: { fontSize: 14, fontFamily: F.heavy, color: C.ink },
  poster: { width: '100%', borderRadius: 18, backgroundColor: C.line },
  sponsor: { width: 120, height: 66, borderRadius: 14, backgroundColor: '#fff', padding: 8, ...shadow },
  sponsorImg: { width: '100%', height: '100%' },
  footer: { textAlign: 'center', color: C.faint, fontFamily: F.medium, fontSize: 12, marginTop: 26 },
});
