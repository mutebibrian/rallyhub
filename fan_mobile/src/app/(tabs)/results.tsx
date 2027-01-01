/** Results: overall classification and each stage, by category; refreshes itself while the rally runs. */
import { useCallback, useMemo, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, keys, type OverallRow, type StageRow } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useMember } from '../../lib/member';
import { useData } from '../../lib/useData';
import { fmtGap, fmtPen, fmtTime } from '../../lib/format';
import { C, F, podium, shadow } from '../../components/theme';
import { CarNo, Chips, ClassTag, Empty, Loading, Locked, Names, OfflineNote, TopBar } from '../../components/ui';

type Row = { kind: 'overall'; r: OverallRow } | { kind: 'stage'; r: StageRow };

export default function ResultsScreen() {
  const { eventId, event, isFollowing } = useStore();
  const m = useMember();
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
  const open = m.isMember || event?.state === 'finished';
  const loader = useCallback(() => api.results(eventId!, cat), [eventId, cat]);
  const res = useData(eventId && open ? keys.results(eventId, cat) : null, eventId && open ? loader : null, live ? 15000 : 0);

  const d = res.data;
  const viewOk = view === 'overall' || !!d?.sections.some((x) => String(x.id) === view);
  const shown = viewOk ? view : 'overall';

  const rows = useMemo<Row[]>(() => {
    if (!d) return [];
    if (shown === 'overall') return d.overall.map((r) => ({ kind: 'overall', r }));
    return (d.stages[shown] ?? []).map((r) => ({ kind: 'stage', r }));
  }, [d, shown]);

  const stageInfo = d?.sections.find((x) => String(x.id) === shown);
  const classified = rows.filter((x) => x.r.pos !== null).length;
  const status = d ? (d.state === 'finished' ? 'Final times' : live ? 'Live · updates by itself' : 'Provisional') : '';

  if (!open) {
    return (
      <View style={st.fill}>
        <TopBar title="Results" subtitle={event?.name} />
        <Locked title="Live results are for fan members" text="Stage times and positions the moment cars finish, for every category. Final results are free once the event has finished."
          cta={m.trialUsed ? 'See the fan packages' : `Start my ${m.plans?.trial_days ?? 10}-day free trial`} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />
      </View>
    );
  }

  return (
    <View style={st.fill}>
      <TopBar title="Results" subtitle={event?.name}
        right={live ? <View style={st.livePill}><View style={st.liveDot} /><Text style={st.liveTxt}>LIVE</Text></View> : null} />
      {!d ? (res.error ? <Empty icon="cloud-offline-outline" title="Can't load the results" text="Check your connection and pull down to try again." /> : <Loading />) : (
        <FlatList
          data={rows}
          keyExtractor={(x) => x.kind + x.r.car}
          refreshControl={<RefreshControl refreshing={res.refreshing} onRefresh={res.refresh} colors={[C.red]} />}
          contentContainerStyle={{ paddingBottom: 30 }}
          ListHeaderComponent={
            <View>
              {res.cached ? <OfflineNote savedAt={res.savedAt} /> : null}
              <View style={st.filters}>
                <Chips label="Stage" value={shown} onChange={setView}
                  items={[{ key: 'overall', label: 'Overall', sub: d.last_stage ? 'after ' + (d.sections.find((x) => x.id === d.last_stage)?.code ?? '') : 'no times yet' },
                    ...d.sections.map((x) => ({ key: String(x.id), label: x.code, sub: x.finished ? `${x.finished} timed` : 'no times' }))]} />
                <Chips small label="Category" value={cat} onChange={setCat} items={d.categories.map((c) => ({ key: c, label: c }))} />
              </View>
              <View style={st.head}>
                <View style={st.headIcon}><Ionicons name={shown === 'overall' ? 'podium' : 'stopwatch'} size={20} color={C.red} /></View>
                <View style={{ flex: 1 }}>
                  <Text style={st.headTitle}>{shown === 'overall' ? 'Overall classification' : `${stageInfo?.code} · ${stageInfo?.name}`}</Text>
                  <Text style={st.headSub}>
                    {shown !== 'overall' && stageInfo?.km ? `${stageInfo.km.toFixed(2)} km · ` : ''}{cat === 'All' ? 'All crews' : cat} · {classified} classified · {status}
                  </Text>
                </View>
              </View>
              {rows.length >= 3 && rows[0].r.pos === 1 ? <Top3 rows={rows.slice(0, 3)} /> : null}
              {rows.length ? (
                <View style={st.colHead}>
                  <Text style={[st.colTxt, { width: 30 }]}>POS</Text>
                  <Text style={[st.colTxt, { flex: 1, marginLeft: 50 }]}>CREW</Text>
                  <Text style={st.colTxt}>{shown === 'overall' ? 'TOTAL' : 'TIME'}</Text>
                </View>
              ) : null}
            </View>
          }
          ListEmptyComponent={<Empty icon="stopwatch-outline" title="No times yet" text={shown === 'overall' ? 'The classification shows here once the first stage times are in.' : 'Times for this stage show here as cars finish.'} />}
          renderItem={({ item, index }) => {
            const fol = isFollowing(item.r.car);
            return (
              <Pressable onPress={() => router.push({ pathname: '/crew/[car]', params: { car: item.r.car } })}
                style={({ pressed }) => [st.row, index === 0 && st.rowFirst, index === rows.length - 1 && st.rowLast, fol && st.follow, pressed && { opacity: 0.7 }]}>
                <Pos pos={item.r.pos} />
                <CarNo n={item.r.car} />
                <View style={{ flex: 1, minWidth: 0 }}>
                  <Names driver={(fol ? '★ ' : '') + item.r.driver} co={item.r.co_driver} nat={item.r.nat} sub={item.r.vehicle} />
                  <ClassTag cls={item.r.cls} cls2={item.r.cls2} />
                </View>
                {item.kind === 'overall' ? <OverallRight r={item.r} /> : <StageRight r={item.r} />}
              </Pressable>
            );
          }}
        />
      )}
    </View>
  );
}

/** The top three as cards above the list. */
function Top3({ rows }: { rows: Row[] }) {
  return (
    <View style={st.top3}>
      {rows.map(({ r }) => (
        <Pressable key={r.car} onPress={() => router.push({ pathname: '/crew/[car]', params: { car: r.car } })} style={[st.topCard, { borderTopColor: podium(r.pos) ?? C.line }]}>
          <View style={[st.topPos, { backgroundColor: podium(r.pos) ?? C.line }]}><Text style={st.topPosTxt}>{r.pos}</Text></View>
          <Text style={st.topCar}>#{r.car}</Text>
          <Text style={st.topName} numberOfLines={1}>{r.driver.split(' ').slice(-1)[0] || r.driver}</Text>
          <Text style={st.topTime}>{fmtTime(r.total)}</Text>
          <Text style={st.topGap}>{r.gap ? fmtGap(r.gap) : r.pos === 1 ? 'Leader' : ''}</Text>
        </Pressable>
      ))}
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
      {r.gap ? <Text style={st.gap}>{fmtGap(r.gap)}</Text> : <Text style={st.leader}>LEADER</Text>}
      {r.penalty > 0 ? <Text style={st.pen}>{fmtPen(r.penalty)} pen</Text> : null}
    </View>
  );
}

function StageRight({ r }: { r: StageRow }) {
  if (r.total === null) return <View style={st.right}><Text style={st.out}>{r.status || 'NO TIME'}</Text></View>;
  return (
    <View style={st.right}>
      <Text style={st.time}>{fmtTime(r.total)}</Text>
      {r.gap ? <Text style={st.gap}>{fmtGap(r.gap)}</Text> : <Text style={st.leader}>FASTEST</Text>}
      {r.penalty > 0 ? <Text style={st.pen}>{fmtPen(r.penalty)} pen</Text> : r.speed ? <Text style={st.small}>{r.speed.toFixed(1)} km/h</Text> : null}
    </View>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  filters: { backgroundColor: C.card, paddingVertical: 2, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: C.line },
  head: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingHorizontal: 16, paddingTop: 16, paddingBottom: 10 },
  headIcon: { width: 40, height: 40, borderRadius: 12, backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center' },
  headTitle: { fontSize: 18, fontFamily: F.black, color: C.ink, letterSpacing: -0.3 },
  headSub: { fontSize: 12.5, fontFamily: F.semi, color: C.mute, marginTop: 2 },
  livePill: { flexDirection: 'row', alignItems: 'center', gap: 5, backgroundColor: C.red, borderRadius: 999, paddingHorizontal: 10, paddingVertical: 5 },
  liveDot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#fff' },
  liveTxt: { color: '#fff', fontFamily: F.heavy, fontSize: 11, letterSpacing: 1 },
  top3: { flexDirection: 'row', gap: 8, paddingHorizontal: 14, paddingBottom: 12 },
  topCard: { flex: 1, backgroundColor: C.card, borderRadius: 16, padding: 10, alignItems: 'center', borderTopWidth: 4, ...shadow },
  topPos: { width: 26, height: 26, borderRadius: 13, alignItems: 'center', justifyContent: 'center', marginTop: -2 },
  topPosTxt: { color: '#fff', fontFamily: F.black, fontSize: 13 },
  topCar: { fontFamily: F.heavy, color: C.red, fontSize: 13, marginTop: 6 },
  topName: { fontFamily: F.bold, color: C.ink, fontSize: 13.5, marginTop: 1 },
  topTime: { fontFamily: F.black, color: C.ink, fontSize: 15, marginTop: 4, fontVariant: ['tabular-nums'] },
  topGap: { fontFamily: F.semi, color: C.mute, fontSize: 11.5, minHeight: 15 },
  colHead: { flexDirection: 'row', alignItems: 'center', paddingHorizontal: 28, paddingBottom: 6 },
  colTxt: { fontFamily: F.heavy, color: C.faint, fontSize: 10.5, letterSpacing: 1 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 12, paddingVertical: 12, backgroundColor: C.card, marginHorizontal: 14, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: C.line },
  rowFirst: { borderTopLeftRadius: 18, borderTopRightRadius: 18 },
  rowLast: { borderBottomLeftRadius: 18, borderBottomRightRadius: 18, borderBottomWidth: 0 },
  follow: { backgroundColor: '#FFF8E1' },
  pos: { width: 30, height: 30, borderRadius: 15, alignItems: 'center', justifyContent: 'center', backgroundColor: C.bg },
  posTxt: { fontFamily: F.black, color: C.ink, fontSize: 13, fontVariant: ['tabular-nums'] },
  right: { alignItems: 'flex-end', minWidth: 80 },
  time: { fontFamily: F.heavy, color: C.ink, fontSize: 15.5, fontVariant: ['tabular-nums'] },
  gap: { fontFamily: F.bold, color: C.red, fontSize: 12, marginTop: 2, fontVariant: ['tabular-nums'] },
  small: { fontFamily: F.medium, color: C.mute, fontSize: 11.5, marginTop: 1, fontVariant: ['tabular-nums'] },
  leader: { fontFamily: F.heavy, color: C.green, fontSize: 10.5, letterSpacing: 0.8, marginTop: 3 },
  pen: { fontFamily: F.heavy, color: C.amber, fontSize: 11.5, marginTop: 1 },
  warn: { fontFamily: F.bold, color: C.amber, fontSize: 11, marginTop: 1 },
  out: { fontFamily: F.black, color: C.red, fontSize: 13 },
});
