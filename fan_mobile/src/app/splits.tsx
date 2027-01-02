/**
 * Split times: each car's time at every split of a stage (from its GPS tracker crossing the split line) and at
 * the finish; the fastest at each point; tap two crews to see where one gained on the other. Members only.
 */
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, hub, keys, type Splits } from '../lib/api';
import { useStore } from '../lib/store';
import { useMember } from '../lib/member';
import { useData } from '../lib/useData';
import { fmtGap, fmtTime } from '../lib/format';
import { C, F, podium, shadow } from '../components/theme';
import { Button, Chips, Empty, Loading, Locked, OfflineNote } from '../components/ui';
import { Pill, useHub } from '../components/hub';

export default function SplitsScreen() {
  const params = useLocalSearchParams<{ sid?: string }>();
  const { eventId, event, following } = useStore();
  const m = useMember();
  const live = event?.state === 'live' || event?.state === 'today';
  const loadRes = useCallback(() => api.results(eventId!, 'All'), [eventId]);
  const res = useData(eventId && m.isMember ? keys.results(eventId, 'All') : null, eventId && m.isMember ? loadRes : null);
  const hd = useHub(m.isMember ? eventId : null);
  const sections = res.data?.sections ?? [];
  const withSplits = new Set((hd.data?.split_stages ?? []).map((x) => x.id));
  const [sid, setSid] = useState<number>(Number(params.sid) || 0);
  const cur = sid || (hd.data?.split_stages[0]?.id ?? res.data?.last_stage ?? sections[0]?.id ?? 0);
  const [data, setData] = useState<{ sid: number; d: Splits; saved: number | null } | null>(null);
  const [err, setErr] = useState(false);
  const [busy, setBusy] = useState(false);
  const [pick, setPick] = useState<string[]>([]);

  const get = useCallback(async () => {
    if (!eventId || !cur || !m.isMember) return;
    setBusy(true);
    try { { const r = await hub.splits(eventId, cur); setData({ sid: cur, d: r.data, saved: r.cached ? r.savedAt : null }); }; setErr(false); } catch { setErr(true); } finally { setBusy(false); }
  }, [eventId, cur, m.isMember]);
  useEffect(() => {
    const first = setTimeout(get, 0);
    const t = live ? setInterval(get, 20000) : undefined;
    return () => { clearTimeout(first); if (t) clearInterval(t); };
  }, [get, live]);

  const d = data && data.sid === cur ? data.d : null;
  const rows = useMemo(() => (d?.rows ?? []).slice().sort((a, b) => (a.pos ?? 999) - (b.pos ?? 999) || (a.finish ?? 1e9) - (b.finish ?? 1e9)), [d]);

  if (!m.isMember) {
    return <Locked title="Split times are for fan members" text="Who is fastest at every split, how far apart two crews are, and where the stage was won."
      cta={m.trialUsed ? 'See the fan packages' : 'Start my free trial'} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />;
  }
  if (!res.data) return res.error ? <Empty icon="cloud-offline-outline" title="Couldn't load the stages" /> : <Loading />;
  if (!sections.length) return <Empty icon="stopwatch-outline" title="No stages yet" />;

  const cols = [...(d?.splits ?? []).map((s) => s.name), 'Finish'];
  const best = (i: number) => d?.fastest[i]?.t ?? null;
  const val = (r: Splits['rows'][number], i: number) => (i < (d?.splits.length ?? 0) ? r.splits[i] : r.finish);
  const a = rows.find((r) => r.car === pick[0]);
  const b = rows.find((r) => r.car === pick[1]);
  const toggle = (car: string) => setPick((p) => (p.includes(car) ? p.filter((c) => c !== car) : [...p, car].slice(-2)));

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <Chips value={cur} onChange={(k) => { setSid(k); setPick([]); }} label="Stage"
        items={sections.map((x) => ({ key: x.id, label: x.code, sub: withSplits.has(x.id) ? 'splits' : undefined }))} />
      <ScrollView contentContainerStyle={{ padding: 14, paddingTop: 4, paddingBottom: a && b ? 200 : 40 }}
        refreshControl={<RefreshControl refreshing={busy && !!d} onRefresh={get} colors={[C.red]} />}>
        {!d ? (err ? <Empty icon="cloud-offline-outline" title="Couldn't load the split times" /> : <Loading />) : (
          <>
            {data?.saved ? <OfflineNote savedAt={data.saved} /> : null}
            <View style={st.head}>
              <Text style={st.title}>{d.section?.code} {d.section?.name}</Text>
              <Pill text={d.provisional ? 'PROVISIONAL' : 'OFFICIAL'} color={d.provisional ? C.amber : C.green} bg={d.provisional ? C.amberSoft : C.greenSoft} />
            </View>
            {!d.splits.length ? <Text style={st.note}>No split points on this stage: finish times only.</Text> : (
              <Text style={st.note}>Split times come from each car’s GPS tracker crossing the split line. They are a guide; official stage times are at the finish.</Text>
            )}

            <Text style={st.h}>Fastest</Text>
            <View style={st.fastRow}>
              {cols.map((c, i) => (
                <View key={c} style={st.fast}>
                  <Text style={st.fastLbl}>{c.toUpperCase()}</Text>
                  <Text style={st.fastVal}>{best(i) ? fmtTime(best(i)) : '–'}</Text>
                  <Text style={st.fastCar} numberOfLines={1}>{d.fastest[i] ? `#${d.fastest[i]!.car} ${d.fastest[i]!.driver}` : ''}</Text>
                </View>
              ))}
            </View>

            <Text style={st.h}>All crews <Text style={st.hint}>· tap two to compare</Text></Text>
            <ScrollView horizontal showsHorizontalScrollIndicator={false}>
              <View style={st.table}>
                <View style={[st.tr, st.thRow]}>
                  <Text style={[st.th, { width: 34 }]}>#</Text>
                  <Text style={[st.th, { width: 150 }]}>CREW</Text>
                  {cols.map((c) => <Text key={c} style={[st.th, st.num]}>{c.toUpperCase()}</Text>)}
                </View>
                {rows.map((r) => {
                  const on = pick.includes(r.car);
                  return (
                    <Pressable key={r.car} onPress={() => toggle(r.car)} style={[st.tr, on && st.on, following.includes(r.car) && !on && st.mine]}>
                      <Text style={[st.pos, { width: 34, color: podium(r.pos) ?? C.ink }]}>{r.pos ?? '–'}</Text>
                      <View style={{ width: 150 }}>
                        <Text style={st.crew} numberOfLines={1}>#{r.car} {r.driver}</Text>
                        {r.status && r.status !== 'classified' && !r.finish ? <Text style={st.status}>{r.status}</Text> : null}
                      </View>
                      {cols.map((c, i) => {
                        const v = val(r, i); const bt = best(i);
                        return (
                          <View key={c} style={st.num}>
                            <Text style={[st.t, v && bt && v <= bt + 0.001 ? { color: C.violet } : null]}>{v ? fmtTime(v, 1) : '–'}</Text>
                            {v && bt && v > bt ? <Text style={st.gap}>{fmtGap(v - bt)}</Text> : null}
                          </View>
                        );
                      })}
                    </Pressable>
                  );
                })}
              </View>
            </ScrollView>
            {!rows.length ? <Empty icon="time-outline" title="No times yet" text="Times appear as cars pass the split lines and the finish." /> : null}
          </>
        )}
      </ScrollView>

      {a && b && d ? (
        <View style={st.cmp}>
          <View style={st.cmpHead}>
            <Text style={st.cmpTitle}>#{a.car} vs #{b.car}</Text>
            <Pressable onPress={() => setPick([])} hitSlop={10}><Ionicons name="close" size={20} color={C.mute} /></Pressable>
          </View>
          <View style={{ flexDirection: 'row', gap: 6 }}>
            {cols.map((c, i) => {
              const va = val(a, i); const vb = val(b, i);
              const diff = va && vb ? va - vb : null;
              return (
                <View key={c} style={st.cmpCell}>
                  <Text style={st.fastLbl}>{c.toUpperCase()}</Text>
                  <Text style={[st.cmpVal, { color: diff === null ? C.faint : diff < 0 ? C.green : diff > 0 ? C.red : C.ink }]}>
                    {diff === null ? '–' : diff === 0 ? 'Level' : `${diff < 0 ? '#' + a.car : '#' + b.car} ${Math.abs(diff).toFixed(1)}s`}
                  </Text>
                </View>
              );
            })}
          </View>
          <Button title="Compare over the whole rally" icon="git-compare" kind="light" style={{ marginTop: 10 }}
            onPress={() => router.push({ pathname: '/compare', params: { a: a.car, b: b.car } })} />
        </View>
      ) : null}
    </View>
  );
}

const st = StyleSheet.create({
  head: { flexDirection: 'row', alignItems: 'center', gap: 10, justifyContent: 'space-between' },
  title: { fontFamily: F.black, fontSize: 18, color: C.ink, flex: 1 },
  note: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 6, lineHeight: 17 },
  h: { fontFamily: F.heavy, fontSize: 15, color: C.ink, marginTop: 18, marginBottom: 8 },
  hint: { fontFamily: F.regular, fontSize: 12.5, color: C.mute },
  fastRow: { flexDirection: 'row', gap: 8, flexWrap: 'wrap' },
  fast: { flexGrow: 1, minWidth: 100, backgroundColor: C.card, borderRadius: 14, padding: 10, borderTopWidth: 3, borderTopColor: C.violet, ...shadow },
  fastLbl: { fontFamily: F.heavy, fontSize: 10, color: C.faint, letterSpacing: 1 },
  fastVal: { fontFamily: F.black, fontSize: 16, color: C.ink, marginTop: 3, fontVariant: ['tabular-nums'] },
  fastCar: { fontFamily: F.semi, fontSize: 11.5, color: C.mute, marginTop: 1 },
  table: { backgroundColor: C.card, borderRadius: 16, paddingHorizontal: 8, ...shadow },
  tr: { flexDirection: 'row', alignItems: 'center', paddingVertical: 9, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  thRow: { borderTopWidth: 0 },
  th: { fontFamily: F.heavy, fontSize: 10, color: C.faint, letterSpacing: 1 },
  num: { width: 86, alignItems: 'flex-end', paddingRight: 6 },
  on: { backgroundColor: '#EEF0FF' },
  mine: { backgroundColor: '#FFFBEB' },
  pos: { fontFamily: F.black, fontSize: 14 },
  crew: { fontFamily: F.bold, fontSize: 13, color: C.ink },
  status: { fontFamily: F.heavy, fontSize: 10, color: C.red },
  t: { fontFamily: F.bold, fontSize: 13, color: C.ink, fontVariant: ['tabular-nums'] },
  gap: { fontFamily: F.regular, fontSize: 11, color: C.mute, fontVariant: ['tabular-nums'] },
  cmp: { position: 'absolute', left: 10, right: 10, bottom: 14, backgroundColor: C.card, borderRadius: 18, padding: 14, borderWidth: 2, borderColor: C.violet, ...shadow },
  cmpHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 },
  cmpTitle: { fontFamily: F.black, fontSize: 16, color: C.ink },
  cmpCell: { flex: 1, backgroundColor: C.bg, borderRadius: 10, padding: 8 },
  cmpVal: { fontFamily: F.heavy, fontSize: 13, marginTop: 3 },
});
