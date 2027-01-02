/**
 * Live: the rally as it happens — cars starting and finishing stages, new leaders, stage winners,
 * penalties, retirements — together with official announcements from rally control.
 * Announcements are for everyone; the automatic timeline is for fan members.
 */
import { useCallback, useEffect, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { hub, type TimelineItem } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useMember } from '../../lib/member';
import { C, F, shadow } from '../../components/theme';
import { Chips, Empty, Loading, OfflineNote, TopBar } from '../../components/ui';
import { when } from '../../components/hub';

type Look = { icon: keyof typeof Ionicons.glyphMap; color: string; bg: string };
const LOOK: Record<string, Look> = {
  start: { icon: 'play', color: C.blue, bg: C.blueSoft },
  finish: { icon: 'flag', color: C.green, bg: C.greenSoft },
  winner: { icon: 'trophy', color: '#B45309', bg: '#FEF3C7' },
  leader: { icon: 'ribbon', color: C.violet, bg: '#EEF0FF' },
  penalty: { icon: 'alert-circle', color: C.amber, bg: C.amberSoft },
  retired: { icon: 'close-circle', color: C.red, bg: C.redSoft },
  official: { icon: 'megaphone', color: '#fff', bg: C.red },
  redflag: { icon: 'flag', color: '#fff', bg: C.red },
  redflag_off: { icon: 'flag-outline', color: C.green, bg: C.greenSoft },
  cancelled: { icon: 'ban', color: C.red, bg: C.redSoft },
  amended: { icon: 'create', color: C.violet, bg: '#EEF0FF' },
};
/** Shown to every fan, member or not: official announcements and safety (red flags, cancelled stages). */
const FREE = ['official', 'redflag', 'redflag_off', 'cancelled'];
type Filter = 'all' | 'mine' | 'official';

export default function Live() {
  const { eventId, event, following } = useStore();
  const m = useMember();
  const [held, setHeld] = useState<{ ev: number; items: TimelineItem[]; at: number; saved: number | null } | null>(null);
  const [err, setErr] = useState(false);
  const [pull, setPull] = useState(false);
  const [filter, setFilter] = useState<Filter>('all');
  const live = event?.state === 'live' || event?.state === 'today';

  const get = useCallback(async () => {
    if (!eventId) return;
    try {
      const r = await hub.feed(eventId);
      setHeld({ ev: eventId, items: r.data.items, at: Date.now(), saved: r.cached ? r.savedAt : null }); setErr(false);
    } catch { setErr(true); }
  }, [eventId]);

  useEffect(() => {
    const first = setTimeout(get, 0);
    const t = live ? setInterval(get, 15000) : undefined;
    return () => { clearTimeout(first); if (t) clearInterval(t); };
  }, [get, live]);

  const items = held && held.ev === eventId ? held.items : null;
  let shown = items ?? [];
  if (!m.isMember || filter === 'official') shown = shown.filter((i) => FREE.includes(i.kind));
  else if (filter === 'mine') shown = shown.filter((i) => FREE.includes(i.kind) || (i.car && following.includes(i.car)));

  return (
    <View style={st.fill}>
      <TopBar title="Live" subtitle={event?.name} right={live ? <View style={st.liveDot}><View style={st.dot} /><Text style={st.liveTxt}>LIVE</Text></View> : undefined} />
      {m.isMember ? (
        <Chips value={filter} onChange={setFilter} small label="Show"
          items={[{ key: 'all', label: 'Everything' }, { key: 'mine', label: `My crews${following.length ? ` (${following.length})` : ''}` }, { key: 'official', label: 'Official' }]} />
      ) : null}
      {!items ? (err ? <Empty icon="cloud-offline-outline" title="Couldn't load the live feed" text="Check your connection and pull down to try again." /> : <Loading />) : (
        <FlatList
          data={shown}
          keyExtractor={(i) => i.id}
          contentContainerStyle={{ padding: 14, paddingTop: m.isMember ? 2 : 14, paddingBottom: 40 }}
          refreshControl={<RefreshControl refreshing={pull} onRefresh={async () => { setPull(true); await get(); setPull(false); }} colors={[C.red]} />}
          ListHeaderComponent={<>{held?.saved ? <OfflineNote savedAt={held.saved} /> : null}{!m.isMember ? (
            <Pressable onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} style={st.upsell}>
              <Ionicons name="lock-closed" size={18} color={C.red} />
              <Text style={st.upsellTxt}>Fan members also see every start and finish, new leaders, stage winners, penalties and retirements as they happen.</Text>
              <Ionicons name="chevron-forward" size={18} color={C.red} />
            </Pressable>
          ) : filter === 'mine' && !following.length ? (
            <View style={st.hint}><Text style={st.hintTxt}>Follow crews with the ★ on the start list or a crew’s page to see only their updates here.</Text></View>
          ) : null}</>}
          ListEmptyComponent={<Empty icon="pulse-outline" title={live ? 'Waiting for the first car' : 'Nothing here yet'}
            text={live ? 'Starts, finishes and announcements appear here the moment they happen.' : 'During the rally, every start, finish, new leader and official announcement appears here.'} />}
          renderItem={({ item, index }) => <Row item={item} last={index === shown.length - 1} following={following} />}
        />
      )}
    </View>
  );
}

function Row({ item, last, following }: { item: TimelineItem; last: boolean; following: string[] }) {
  const look = LOOK[item.kind] ?? LOOK.start;
  if (item.kind === 'official') {
    const urgent = ['closure', 'cancel', 'safety'].includes(item.post_kind ?? '');
    return (
      <Pressable onPress={() => item.post && router.push({ pathname: '/post/[id]', params: { id: String(item.post) } })}
        style={[st.post, urgent && { borderColor: C.red, borderWidth: 1.5 }]} accessibilityRole="button">
        <View style={st.postHead}>
          <View style={[st.postIcon, { backgroundColor: urgent ? C.red : C.ink }]}><Ionicons name={urgent ? 'warning' : 'megaphone'} size={14} color="#fff" /></View>
          <Text style={[st.postLabel, urgent && { color: C.red }]}>{(item.label ?? 'Official').toUpperCase()}</Text>
          {item.pinned ? <Ionicons name="pin" size={13} color={C.mute} /> : null}
          <View style={{ flex: 1 }} />
          <Text style={st.at}>{when(item.at)}</Text>
        </View>
        <Text style={st.postTitle}>{item.title}</Text>
        {item.body ? <Text style={st.postBody} numberOfLines={4}>{item.body}</Text> : null}
        {item.comments_on ? <Text style={st.comments}><Ionicons name="chatbubble-outline" size={12} color={C.mute} /> {item.comments ? `${item.comments} comment${item.comments > 1 ? 's' : ''}` : 'Comment'}</Text> : null}
      </Pressable>
    );
  }
  const mine = !!item.car && following.includes(item.car);
  return (
    <Pressable onPress={() => item.car && router.push({ pathname: '/crew/[car]', params: { car: item.car } })} style={st.row} accessibilityRole="button">
      <View style={st.rail}>
        <View style={[st.icon, { backgroundColor: look.bg }]}><Ionicons name={look.icon} size={15} color={look.color} /></View>
        {!last ? <View style={st.railLine} /> : null}
      </View>
      <View style={[st.body, mine && st.mine, item.kind === 'redflag' && st.red]}>
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
          <Text style={st.title} numberOfLines={2}>{item.title}</Text>
          {mine ? <Ionicons name="star" size={13} color={C.gold} /> : null}
        </View>
        {item.body ? <Text style={st.sub} numberOfLines={2}>{item.body}</Text> : null}
        <Text style={st.at}>{when(item.at)}</Text>
      </View>
    </Pressable>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  liveDot: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: C.red, paddingHorizontal: 10, paddingVertical: 5, borderRadius: 999 },
  dot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#fff' },
  liveTxt: { color: '#fff', fontFamily: F.black, fontSize: 11, letterSpacing: 1 },
  upsell: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: C.redSoft, padding: 12, borderRadius: 14, marginBottom: 12 },
  upsellTxt: { flex: 1, fontFamily: F.semi, fontSize: 13, color: '#7F1D1D', lineHeight: 18 },
  hint: { backgroundColor: C.amberSoft, padding: 12, borderRadius: 12, marginBottom: 10 },
  hintTxt: { fontFamily: F.semi, fontSize: 13, color: '#92400E' },
  row: { flexDirection: 'row', gap: 12 },
  rail: { alignItems: 'center', width: 30 },
  icon: { width: 30, height: 30, borderRadius: 15, alignItems: 'center', justifyContent: 'center' },
  railLine: { flex: 1, width: 2, backgroundColor: C.line, marginVertical: 2 },
  body: { flex: 1, backgroundColor: C.card, borderRadius: 14, padding: 11, marginBottom: 10, ...shadow },
  mine: { borderLeftWidth: 3, borderLeftColor: C.gold },
  red: { borderWidth: 1.5, borderColor: C.red },
  title: { flex: 1, fontFamily: F.bold, fontSize: 14, color: C.ink },
  sub: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 2 },
  at: { fontFamily: F.semi, fontSize: 11.5, color: C.faint, marginTop: 4 },
  post: { backgroundColor: C.card, borderRadius: 16, padding: 14, marginBottom: 12, ...shadow },
  postHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  postIcon: { width: 24, height: 24, borderRadius: 7, alignItems: 'center', justifyContent: 'center' },
  postLabel: { fontFamily: F.heavy, fontSize: 11, color: C.ink, letterSpacing: 1 },
  postTitle: { fontFamily: F.heavy, fontSize: 16, color: C.ink, marginTop: 8 },
  postBody: { fontFamily: F.regular, fontSize: 13.5, color: C.ink2, marginTop: 4, lineHeight: 19 },
  comments: { fontFamily: F.semi, fontSize: 12, color: C.mute, marginTop: 8 },
});

