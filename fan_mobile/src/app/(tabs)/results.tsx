/** Results: overall classification and each stage, by category; refreshes itself while the rally runs. */
import { useCallback, useMemo, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { api, keys, type OverallRow, type StageRow } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useData } from '../../lib/useData';
import { fmtGap, fmtPen, fmtTime } from '../../lib/format';
import { C, podium } from '../../components/theme';
import { CarNo, Chips, ClassTag, Empty, Loading, Names, OfflineNote, TopBar } from '../../components/ui';

type Row = { kind: 'overall'; r: OverallRow } | { kind: 'stage'; r: StageRow };

export default function ResultsScreen() {
  const { eventId, event, isFollowing } = useStore();
  const params = useLocalSearchParams<{ stage?: string }>();
  // What the fan picked, for this event (and for the stage an alert or link asked for)
  const [catPick, setCatPick] = useState<{ ev: number | null; cat: string } | null>(null);
  const cat = catPick && catPick.ev === eventId ? catPick.cat : 'All';
  const setCat = (c: string) => setCatPick({ ev: eventId, cat: c });
  const asked = `${eventId}|${params.stage ?? ''}`;
  const [viewPick, setViewPick] = useState<{ asked: string; view: string } | null>(null);
  const view = viewPick && viewPick.asked === asked ? viewPick.view : params.stage || 'overall';
  const setView = (v: string) => setViewPick({ asked, view: v });
  const live = event?.state === 'live' || event?.state === 'today';
  const loader = useCallback(() => api.results(eventId!, cat), [eventId, cat]);
  const res = useData(eventId ? keys.results(eventId, cat) : null, eventId ? loader : null, live ? 15000 : 0);


  const d = res.data;
  const viewOk = view === 'overall' || !!d?.sections.some((x) => String(x.id) === view);
  const shown = viewOk ? view : 'overall';

  const rows = useMemo<Row[]>(() => {
    if (!d) return [];
    if (shown === 'overall') return d.overall.map((r) => ({ kind: 'overall', r }));
    return (d.stages[shown] ?? []).map((r) => ({ kind: 'stage', r }));
  }, [d, shown]);

  const stageInfo = d?.sections.find((x) => String(x.id) === shown);
  const status = d ? (d.state === 'finished' ? 'Final times' : live ? 'Live · updates by itself' : 'Provisional') : '';

  return (
    <View style={st.fill}>
      <TopBar title="Results" subtitle={event?.name} />
      {!d ? (res.error ? <Empty icon="cloud-offline-outline" title="Can't load the results" text="Check your connection and pull down to try again." /> : <Loading />) : (
        <FlatList
          data={rows}
          keyExtractor={(x) => x.kind + x.r.car}
          refreshControl={<RefreshControl refreshing={res.refreshing} onRefresh={res.refresh} colors={[C.red]} />}
          contentContainerStyle={{ paddingBottom: 30 }}
          ListHeaderComponent={
            <View>
              {res.cached ? <OfflineNote savedAt={res.savedAt} /> : null}
              <Chips label="Category" value={cat} onChange={setCat} items={d.categories.map((c) => ({ key: c, label: c }))} />
              <Chips label="Stage" value={shown} onChange={setView}
                items={[{ key: 'overall', label: 'Overall', sub: d.last_stage ? 'after ' + (d.sections.find((x) => x.id === d.last_stage)?.code ?? '') : 'no times yet' },
                  ...d.sections.map((x) => ({ key: String(x.id), label: x.code, sub: x.finished ? `${x.finished} timed` : 'no times' }))]} />
              <View style={st.head}>
                <View style={{ flex: 1 }}>
                  <Text style={st.headTitle}>{shown === 'overall' ? 'Overall classification' : `${stageInfo?.code} · ${stageInfo?.name}`}</Text>
                  <Text style={st.headSub}>
                    {shown !== 'overall' && stageInfo?.km ? `${stageInfo.km.toFixed(2)} km · ` : ''}{cat === 'All' ? 'All crews' : cat} · {status}
                  </Text>
                </View>
                {live ? <View style={st.livePill}><View style={st.liveDot} /><Text style={st.liveTxt}>LIVE</Text></View> : null}
              </View>
            </View>
          }
          ListEmptyComponent={<Empty icon="stopwatch-outline" title="No times yet" text={shown === 'overall' ? 'The classification shows here once the first stage times are in.' : 'Times for this stage show here as cars finish.'} />}
          renderItem={({ item, index }) => (
            <Pressable onPress={() => router.push({ pathname: '/crew/[car]', params: { car: item.r.car } })}
              style={({ pressed }) => [st.row, index % 2 === 1 && st.zebra, isFollowing(item.r.car) && st.follow, pressed && { opacity: 0.7 }]}>
              <Pos pos={item.r.pos} />
              <CarNo n={item.r.car} />
              <View style={{ flex: 1, minWidth: 0 }}>
                <Names driver={item.r.driver} co={item.r.co_driver} nat={item.r.nat} sub={item.r.vehicle} />
                <ClassTag cls={item.r.cls} cls2={item.r.cls2} />
              </View>
              {item.kind === 'overall' ? <OverallRight r={item.r} /> : <StageRight r={item.r} />}
            </Pressable>
          )}
        />
      )}
    </View>
  );
}

function Pos({ pos }: { pos: number | null }) {
  const c = podium(pos);
  return (
    <View style={[st.pos, c ? { backgroundColor: c } : null]}>
      <Text style={[st.posTxt, c ? { color: '#fff' } : null]}>{pos ?? '–'}</Text>
    </View>
  );
}

function OverallRight({ r }: { r: OverallRow }) {
  if (r.out) return <View style={st.right}><Text style={st.out}>{r.out_status || 'OUT'}</Text>{r.out_at ? <Text style={st.small}>{r.out_at}</Text> : null}</View>;
  if (r.missing.length) return <View style={st.right}><Text style={st.time}>{fmtTime(r.total)}</Text><Text style={st.warn}>No time {r.missing.join(', ')}</Text></View>;
  return (
    <View style={st.right}>
      <Text style={st.time}>{fmtTime(r.total)}</Text>
      {r.gap ? <Text style={st.small}>{fmtGap(r.gap)}</Text> : <Text style={st.leader}>Leader</Text>}
      {r.penalty > 0 ? <Text style={st.pen}>{fmtPen(r.penalty)} pen</Text> : null}
    </View>
  );
}

function StageRight({ r }: { r: StageRow }) {
  if (r.total === null) return <View style={st.right}><Text style={st.out}>{r.status || 'NO TIME'}</Text></View>;
  return (
    <View style={st.right}>
      <Text style={st.time}>{fmtTime(r.total)}</Text>
      {r.gap ? <Text style={st.small}>{fmtGap(r.gap)}</Text> : <Text style={st.leader}>Fastest</Text>}
      {r.penalty > 0 ? <Text style={st.pen}>{fmtPen(r.penalty)} pen</Text> : r.speed ? <Text style={st.small}>{r.speed.toFixed(1)} km/h</Text> : null}
    </View>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  head: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 16, paddingTop: 4, paddingBottom: 10 },
  headTitle: { fontSize: 17, fontWeight: '900', color: C.ink },
  headSub: { fontSize: 12.5, color: C.mute, marginTop: 2, fontWeight: '600' },
  livePill: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: C.red, borderRadius: 999, paddingHorizontal: 9, paddingVertical: 4 },
  liveDot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#fff' },
  liveTxt: { color: '#fff', fontWeight: '900', fontSize: 11, letterSpacing: 1 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, paddingVertical: 11, backgroundColor: C.card, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: C.line },
  zebra: { backgroundColor: '#FAFBFC' },
  follow: { backgroundColor: '#FFF9E6' },
  pos: { width: 28, height: 28, borderRadius: 14, alignItems: 'center', justifyContent: 'center', backgroundColor: C.bg },
  posTxt: { fontWeight: '900', color: C.ink, fontSize: 13, fontVariant: ['tabular-nums'] },
  right: { alignItems: 'flex-end', minWidth: 78 },
  time: { fontWeight: '800', color: C.ink, fontSize: 15, fontVariant: ['tabular-nums'] },
  small: { color: C.mute, fontSize: 12, marginTop: 1, fontVariant: ['tabular-nums'] },
  leader: { color: C.green, fontSize: 11, fontWeight: '800', marginTop: 2 },
  pen: { color: C.red, fontSize: 11.5, fontWeight: '800', marginTop: 1 },
  warn: { color: C.amber, fontSize: 11, fontWeight: '700', marginTop: 1 },
  out: { color: C.red, fontWeight: '900', fontSize: 13 },
});
