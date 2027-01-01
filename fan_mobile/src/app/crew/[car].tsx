/** One crew: who they are, where they stand, and their time on every stage. */
import { useCallback } from 'react';
import { RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Stack, useLocalSearchParams } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, keys } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useData } from '../../lib/useData';
import { flag, fmtGap, fmtPen, fmtTime } from '../../lib/format';
import { C, F, podium, shadow } from '../../components/theme';
import { Button, Card, CarNo, ClassTag, Empty, Loading, SectionTitle } from '../../components/ui';

export default function CrewScreen() {
  const { car } = useLocalSearchParams<{ car: string }>();
  const { eventId, event, isFollowing, toggleFollow } = useStore();
  const live = event?.state === 'live' || event?.state === 'today';
  const loadRes = useCallback(() => api.results(eventId!, 'All'), [eventId]);
  const loadSl = useCallback(() => api.startList(eventId!), [eventId]);
  const res = useData(eventId ? keys.results(eventId, 'All') : null, eventId ? loadRes : null, live ? 20000 : 0);
  const sl = useData(eventId ? keys.startList(eventId) : null, eventId ? loadSl : null);

  const o = res.data?.overall.find((r) => r.car === car);
  const se = sl.data?.entries.find((e) => e.car === car);
  const crew = o ?? (se ? { car: se.car, driver: se.driver, co_driver: se.co_driver, nat: '', vehicle: se.vehicle, team: se.team, cls: se.class, cls2: se.division } : null);
  const following = isFollowing(String(car));

  if (!res.data && !sl.data) return <Loading />;
  if (!crew) return <Empty icon="help-circle-outline" title={`Car ${car}`} text="This crew is not in this event's results or start list." />;

  const stages = (res.data?.sections ?? []).map((x) => {
    const list = res.data?.stages[String(x.id)] ?? [];
    const row = list.find((r) => r.car === car);
    return { x, row };
  });

  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingBottom: 30 }}
      refreshControl={<RefreshControl refreshing={res.refreshing} onRefresh={() => { res.refresh(); sl.refresh(); }} colors={[C.red]} />}>
      <Stack.Screen options={{ title: `Car ${car}` }} />
      <Card style={st.head}>
        <CarNo n={String(car)} big />
        <View style={{ flex: 1 }}>
          <Text style={st.driver}>{flag(crew.nat) ? flag(crew.nat) + ' ' : ''}{crew.driver}</Text>
          {crew.co_driver ? <Text style={st.co}>{crew.co_driver}</Text> : null}
          <Text style={st.car}>{[crew.vehicle, crew.team].filter(Boolean).join(' · ')}</Text>
          <ClassTag cls={crew.cls} cls2={crew.cls2} />
        </View>
      </Card>
      <View style={{ marginTop: 10 }}>
        <Button title={following ? 'Following' : 'Follow this crew'} icon={following ? 'star' : 'star-outline'} kind={following ? 'light' : 'red'} onPress={() => toggleFollow(String(car))} />
      </View>

      {o ? (
        <View style={st.stats}>
          <Stat label="Position" value={o.out ? o.out_status || 'OUT' : o.pos ? 'P' + o.pos : '–'} color={podium(o.pos) ?? undefined} />
          <Stat label="Total" value={o.out ? '–' : fmtTime(o.total)} />
          <Stat label="Gap" value={o.out || !o.pos ? '–' : o.gap ? fmtGap(o.gap) : 'Leader'} />
        </View>
      ) : null}
      {o?.out && o.out_at ? <Text style={st.note}>Out on {o.out_at}.</Text> : null}
      {o?.penalty ? (
        <Card style={st.penCard}>
          <Text style={st.penTitle}>Penalties {fmtPen(o.penalty)}</Text>
          {o.penalties.map((p, i) => <Text key={i} style={st.penItem}>• {p}</Text>)}
        </Card>
      ) : null}

      {se ? (
        <>
          <SectionTitle>Start</SectionTitle>
          <Card style={st.startRow}>
            <Ionicons name="time-outline" size={20} color={C.red} />
            <Text style={st.startTxt}>Start {se.group}{se.time ? ` · ${se.time}` : ''}{se.lane ? ` · Lane ${se.lane}` : ''}</Text>
          </Card>
        </>
      ) : null}

      <SectionTitle>Stage times</SectionTitle>
      <Card style={{ paddingVertical: 2 }}>
        {stages.length ? stages.map(({ x, row }, i) => (
          <View key={x.id} style={[st.stage, i > 0 && st.line]}>
            <Text style={st.code}>{x.code}</Text>
            <View style={{ flex: 1 }}>
              <Text style={st.stageName} numberOfLines={1}>{x.name}</Text>
              {row?.speed ? <Text style={st.small}>{row.speed.toFixed(1)} km/h</Text> : null}
            </View>
            {row && row.total !== null ? (
              <View style={{ alignItems: 'flex-end' }}>
                <Text style={st.time}>{fmtTime(row.total)}</Text>
                <Text style={st.small}>{row.pos ? `P${row.pos}` : ''}{row.gap ? '  ' + fmtGap(row.gap) : row.pos === 1 ? '  fastest' : ''}{row.penalty ? `  ${fmtPen(row.penalty)}` : ''}</Text>
              </View>
            ) : <Text style={st.none}>{row?.status && row.status !== 'classified' ? row.status : 'no time'}</Text>}
          </View>
        )) : <Text style={st.small}>No stages yet.</Text>}
      </Card>
    </ScrollView>
  );
}

function Stat({ label, value, color }: { label: string; value: string; color?: string }) {
  return (
    <View style={st.stat}>
      <Text style={[st.statVal, color ? { color } : null]}>{value}</Text>
      <Text style={st.statLbl}>{label}</Text>
    </View>
  );
}

const st = StyleSheet.create({
  head: { flexDirection: 'row', gap: 14, alignItems: 'flex-start' },
  driver: { fontSize: 19, fontFamily: F.black, color: C.ink },
  co: { fontSize: 15, color: C.mute, marginTop: 2, fontFamily: F.semi },
  car: { fontFamily: F.regular, fontSize: 13, color: C.faint, marginTop: 4 },
  stats: { flexDirection: 'row', gap: 10, marginTop: 14 },
  stat: { flex: 1, backgroundColor: C.card, borderRadius: 16, paddingVertical: 14, alignItems: 'center', borderTopWidth: 3, borderTopColor: C.red, ...shadow },
  statVal: { color: C.ink, fontSize: 18, fontFamily: F.black, fontVariant: ['tabular-nums'] },
  statLbl: { color: C.mute, fontSize: 11, fontFamily: F.bold, marginTop: 3, textTransform: 'uppercase', letterSpacing: 1 },
  note: { color: C.red, fontFamily: F.bold, marginTop: 8 },
  penCard: { marginTop: 12, backgroundColor: C.redSoft, borderColor: '#FBCACA' },
  penTitle: { color: '#7F1D1D', fontFamily: F.black },
  penItem: { color: '#7F1D1D', marginTop: 4 },
  startRow: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  startTxt: { fontSize: 15, fontFamily: F.bold, color: C.ink },
  stage: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12 },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  code: { fontFamily: F.black, color: C.red, width: 48 },
  stageName: { color: C.ink, fontFamily: F.semi },
  time: { fontFamily: F.heavy, color: C.ink, fontSize: 15, fontVariant: ['tabular-nums'] },
  small: { color: C.mute, fontFamily: F.regular, fontSize: 12, marginTop: 1, fontVariant: ['tabular-nums'] },
  none: { color: C.faint, fontFamily: F.bold, fontSize: 12, textTransform: 'uppercase' },
});
