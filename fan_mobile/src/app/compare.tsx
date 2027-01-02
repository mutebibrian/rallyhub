/** Compare two crews over the whole rally: every stage time, who was faster, the running gap and positions after each stage. */
import { useCallback, useEffect, useMemo, useState } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { api, hub, hubKeys, keys, type OverallRow, type Splits } from '../lib/api';
import { useStore } from '../lib/store';
import { useMember } from '../lib/member';
import { useData } from '../lib/useData';
import { fmtTime } from '../lib/format';
import { C, F, shadow } from '../components/theme';
import { Card, CarNo, Chips, Empty, Loading, Locked, OfflineNote } from '../components/ui';
import { Pill, useHub } from '../components/hub';

export default function Compare() {
  const p = useLocalSearchParams<{ a?: string; b?: string }>();
  const { eventId, event, following } = useStore();
  const m = useMember();
  const live = event?.state === 'live' || event?.state === 'today';
  const loadRes = useCallback(() => api.results(eventId!, 'All'), [eventId]);
  const res = useData(eventId && m.isMember ? keys.results(eventId, 'All') : null, eventId && m.isMember ? loadRes : null, live ? 30000 : 0);
  const rows = useMemo(() => res.data?.overall ?? [], [res.data]);
  const [a, setA] = useState(p.a ?? following[0] ?? '');
  const [b, setB] = useState(p.b ?? following[1] ?? '');
  const hd = useHub(m.isMember ? eventId : null);
  const splitStages = useMemo(() => hd.data?.split_stages ?? [], [hd.data]);
  const [ss, setSs] = useState<number>(0);
  const cur = ss || splitStages[splitStages.length - 1]?.id || 0;
  const [sp, setSp] = useState<{ sid: number; d: Splits } | null>(null);
  useEffect(() => {
    if (!eventId || !cur || !m.isMember) return;
    let alive = true;
    const get = () => hub.splits(eventId, cur).then((r) => { if (alive) setSp({ sid: cur, d: r.data }); }).catch(() => {});
    get();
    const t = live ? setInterval(get, 30000) : undefined;
    return () => { alive = false; if (t) clearInterval(t); };
  }, [eventId, cur, live, m.isMember]);

  /** Position of every crew after each stage, from the running totals of crews that have a time on every stage so far. */
  const posAfter = useMemo(() => {
    const out: Record<string, Record<string, number>> = {};
    const secs = res.data?.sections ?? [];
    const run: Record<string, number> = {};
    const alive = new Set(rows.map((r) => r.car));
    for (const x of secs) {
      const k = String(x.id);
      const list: [string, number][] = [];
      for (const r of rows) {
        if (!alive.has(r.car)) continue;
        const t = r.st[k];
        if (!t || !t[0]) { alive.delete(r.car); continue; }
        run[r.car] = (run[r.car] ?? 0) + t[0] + (t[1] || 0);
        list.push([r.car, run[r.car]]);
      }
      list.sort((u, v) => u[1] - v[1]);
      out[k] = Object.fromEntries(list.map(([car], i) => [car, i + 1]));
    }
    return out;
  }, [rows, res.data]);

  if (!m.isMember) {
    return <Locked title="Crew comparison is for fan members" text="Put two crews side by side: every stage, who was faster and by how much, and how their positions changed."
      cta={m.trialUsed ? 'See the fan packages' : 'Start my free trial'} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />;
  }
  if (!res.data) return res.error ? <Empty icon="cloud-offline-outline" title="Couldn't load the results" /> : <Loading />;
  if (!rows.length) return <Empty icon="git-compare-outline" title="No results yet" text="Come back once the first stage has times." />;

  const chips = rows.map((r) => ({ key: r.car, label: '#' + r.car, sub: r.driver.split(' ').slice(-1)[0] }));
  const A = rows.find((r) => r.car === a);
  const B = rows.find((r) => r.car === b);
  let gap = 0; let winsA = 0; let winsB = 0;
  const lines: { k: string; code: string; va: number | null; vb: number | null; d: number | null; gap: number; pa?: number; pb?: number }[] = [];
  if (A && B) {
    for (const x of res.data.sections) {
      const k = String(x.id);
      const ta = A.st[k]; const tb = B.st[k];
      const va = ta && ta[0] ? ta[0] + (ta[1] || 0) : null;
      const vb = tb && tb[0] ? tb[0] + (tb[1] || 0) : null;
      const d = va !== null && vb !== null ? va - vb : null;
      if (d !== null) { gap += d; if (d < 0) winsA++; else if (d > 0) winsB++; }
      lines.push({ k, code: x.code, va, vb, d, gap, pa: posAfter[k]?.[A.car], pb: posAfter[k]?.[B.car] });
    }
  }

  const spd = sp && sp.sid === cur ? sp.d : null;
  const sa = spd?.rows.find((x) => x.car === a);
  const sb = spd?.rows.find((x) => x.car === b);
  const splitLines = spd && sa && sb
    ? [...spd.splits.map((x, i) => ({ name: x.name, ta: sa.splits[i] ?? null, tb: sb.splits[i] ?? null })), { name: 'Finish', ta: sa.finish, tb: sb.finish }]
    : [];

  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ paddingBottom: 40 }}>
      {res.cached ? <OfflineNote savedAt={res.savedAt} /> : null}
      <Text style={st.lbl}>CREW A</Text>
      <Chips value={a} onChange={setA} small items={chips.filter((c) => c.key !== b)} label="Crew A" />
      <Text style={st.lbl}>CREW B</Text>
      <Chips value={b} onChange={setB} small items={chips.filter((c) => c.key !== a)} label="Crew B" />
      {!A || !B ? <Empty icon="git-compare-outline" title="Pick two crews" text="Choose crew A and crew B above." /> : (
        <View style={{ padding: 14 }}>
          <View style={st.vs}>
            <Side r={A} color={C.blue} />
            <Text style={st.vsTxt}>VS</Text>
            <Side r={B} color={C.red} right />
          </View>
          {A.total && B.total && !A.out && !B.out ? (
            <Card style={{ marginTop: 10, alignItems: 'center' }}>
              <Text style={st.big}>{`#${A.total < B.total ? A.car : B.car} ahead by ${Math.abs(A.total - B.total).toFixed(1)}s`}</Text>
              <Text style={st.small}>Overall, after every stage both have finished (penalties included).</Text>
            </Card>
          ) : null}

          <View style={st.table}>
            <View style={[st.tr, { borderTopWidth: 0 }]}>
              <Text style={[st.th, { width: 46 }]}>STAGE</Text>
              <Text style={[st.th, st.c, st.ch]}>#{A.car}</Text>
              <Text style={[st.th, st.c, st.ch]}>#{B.car}</Text>
              <Text style={[st.th, st.c, st.ch]}>FASTER</Text>
              <Text style={[st.th, st.c, st.ch]}>RUNNING</Text>
            </View>
            {lines.map((l) => (
              <View key={l.k} style={st.tr}>
                <Text style={[st.code, { width: 46 }]}>{l.code}</Text>
                <View style={st.c}><Text style={st.t}>{l.va ? fmtTime(l.va, 1) : '–'}</Text>{l.pa ? <Text style={st.p}>P{l.pa}</Text> : null}</View>
                <View style={st.c}><Text style={st.t}>{l.vb ? fmtTime(l.vb, 1) : '–'}</Text>{l.pb ? <Text style={st.p}>P{l.pb}</Text> : null}</View>
                <View style={st.c}>{l.d === null ? <Text style={st.p}>–</Text> : l.d === 0 ? <Text style={st.p}>level</Text> :
                  <Text style={[st.t, { color: l.d < 0 ? C.blue : C.red }]}>#{l.d < 0 ? A.car : B.car} {Math.abs(l.d).toFixed(1)}</Text>}</View>
                <View style={st.c}>{l.d === null ? <Text style={st.p}>–</Text> :
                  <Text style={[st.p, { color: l.gap < 0 ? C.blue : l.gap > 0 ? C.red : C.mute }]}>{l.gap === 0 ? 'level' : `#${l.gap < 0 ? A.car : B.car} +${Math.abs(l.gap).toFixed(1)}`}</Text>}</View>
              </View>
            ))}
          </View>
          <View style={{ flexDirection: 'row', gap: 8, marginTop: 12, flexWrap: 'wrap' }}>
            <Pill text={`#${A.car} faster on ${winsA} stage${winsA === 1 ? '' : 's'}`} color={C.blue} bg={C.blueSoft} />
            <Pill text={`#${B.car} faster on ${winsB} stage${winsB === 1 ? '' : 's'}`} color={C.red} bg={C.redSoft} />
          </View>
          <Text style={st.small}>Times include penalties. P = overall position after that stage. {res.data.status === 'official' || res.data.status === 'amended' ? 'Official classification.' : 'Provisional until the official classification.'}</Text>

          {splitStages.length ? (
            <>
              <Text style={st.h2}>Split times</Text>
              <Chips value={cur} onChange={setSs} small label="Stage" items={splitStages.map((x) => ({ key: x.id, label: x.code }))} />
              {!spd ? <Loading /> : !sa || !sb ? (
                <Text style={st.small}>No split times for both crews on this stage yet.</Text>
              ) : (
                <View style={st.table}>
                  <View style={[st.tr, { borderTopWidth: 0 }]}>
                    <Text style={[st.th, { width: 70 }]}>POINT</Text>
                    <Text style={[st.th, st.c, st.ch]}>#{A.car}</Text>
                    <Text style={[st.th, st.c, st.ch]}>#{B.car}</Text>
                    <Text style={[st.th, st.c, st.ch]}>GAP</Text>
                  </View>
                  {splitLines.map((l) => {
                    const d = l.ta != null && l.tb != null ? l.ta - l.tb : null;
                    return (
                      <View key={l.name} style={st.tr}>
                        <Text style={[st.code, { width: 70, fontSize: 12 }]} numberOfLines={1}>{l.name}</Text>
                        <Text style={[st.t, st.c, { textAlign: 'right' }]}>{l.ta != null ? fmtTime(l.ta, 1) : '–'}</Text>
                        <Text style={[st.t, st.c, { textAlign: 'right' }]}>{l.tb != null ? fmtTime(l.tb, 1) : '–'}</Text>
                        <View style={st.c}>{d === null ? <Text style={st.p}>–</Text> : d === 0 ? <Text style={st.p}>level</Text> :
                          <Text style={[st.t, { color: d < 0 ? C.blue : C.red }]}>#{d < 0 ? A.car : B.car} {Math.abs(d).toFixed(1)}</Text>}</View>
                      </View>
                    );
                  })}
                </View>
              )}
              <View style={{ marginTop: 6 }}>
                <Pill text={spd?.provisional === false ? 'OFFICIAL' : 'PROVISIONAL'} color={spd?.provisional === false ? C.green : C.amber} bg={spd?.provisional === false ? C.greenSoft : C.amberSoft} />
              </View>
              <Text style={st.small}>Split times come from each car’s GPS tracker crossing the split line. The gap shows who was ahead at each point of the stage.</Text>
            </>
          ) : null}
          <HeadToHead a={A} b={B} />
        </View>
      )}
    </ScrollView>
  );
}

/** The two drivers at earlier events in Rally Hub: who finished ahead, and stage wins. */
function HeadToHead({ a, b }: { a: OverallRow; b: OverallRow }) {
  const load = useCallback(() => hub.h2h(a.driver, b.driver), [a.driver, b.driver]);
  const ok = !!a.driver && !!b.driver;
  const h = useData(ok ? hubKeys.h2h(a.driver, b.driver) : null, ok ? load : null);
  const d = h.data;
  if (!ok) return null;
  return (
    <>
      <Text style={st.h2}>Head to head</Text>
      <Text style={[st.small, { textAlign: 'left', marginTop: 0 }]}>{a.driver} and {b.driver} at every event timed by Rally Hub.</Text>
      {!d ? (h.error ? <Text style={st.small}>Couldn’t load their history.</Text> : <Loading />) : !d.events.length ? (
        <Card style={{ marginTop: 10 }}><Text style={st.small}>They haven’t met at an earlier event in Rally Hub yet.</Text></Card>
      ) : (
        <>
          <View style={st.vs}>
            <View style={[st.hh, { borderTopColor: C.blue }]}><Text style={[st.hhN, { color: C.blue }]}>{d.a_ahead}</Text><Text style={st.p}>finished ahead</Text><Text style={st.p}>{d.a_stage_wins} stage wins</Text></View>
            <Text style={st.vsTxt}>{d.events.length} event{d.events.length === 1 ? '' : 's'}</Text>
            <View style={[st.hh, { borderTopColor: C.red }]}><Text style={[st.hhN, { color: C.red }]}>{d.b_ahead}</Text><Text style={st.p}>finished ahead</Text><Text style={st.p}>{d.b_stage_wins} stage wins</Text></View>
          </View>
          <View style={st.table}>
            {d.events.map((e, i) => (
              <View key={e.event_id} style={[st.tr, i === 0 && { borderTopWidth: 0 }]}>
                <View style={{ flex: 2 }}>
                  <Text style={[st.t, { fontSize: 12 }]} numberOfLines={1}>{e.event}</Text>
                  <Text style={st.p}>{e.date}</Text>
                </View>
                <Text style={[st.t, st.c, { textAlign: 'right', color: e.ahead === 'a' ? C.blue : C.ink }]}>{e.a.pos ? 'P' + e.a.pos : 'OUT'}</Text>
                <Text style={[st.t, st.c, { textAlign: 'right', color: e.ahead === 'b' ? C.red : C.ink }]}>{e.b.pos ? 'P' + e.b.pos : 'OUT'}</Text>
              </View>
            ))}
          </View>
          <Text style={st.small}>Overall finishing positions. Left: {a.driver}. Right: {b.driver}.</Text>
        </>
      )}
    </>
  );
}

function Side({ r, color, right }: { r: OverallRow; color: string; right?: boolean }) {
  return (
    <View style={[st.side, { borderTopColor: color }, right && { alignItems: 'flex-end' }]}>
      <CarNo n={r.car} />
      <Text style={st.name} numberOfLines={1}>{r.driver}</Text>
      <Text style={[st.pos, { color }]}>{r.out ? r.out_status || 'OUT' : r.pos ? `P${r.pos}` : '–'}</Text>
    </View>
  );
}

const st = StyleSheet.create({
  lbl: { fontFamily: F.heavy, fontSize: 10.5, color: C.faint, letterSpacing: 1, marginLeft: 16, marginTop: 10 },
  vs: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  vsTxt: { fontFamily: F.black, fontSize: 16, color: C.faint },
  side: { flex: 1, backgroundColor: C.card, borderRadius: 16, padding: 12, borderTopWidth: 4, gap: 4, ...shadow },
  name: { fontFamily: F.heavy, fontSize: 14, color: C.ink },
  pos: { fontFamily: F.black, fontSize: 20 },
  hh: { flex: 1, backgroundColor: C.card, borderRadius: 16, padding: 12, borderTopWidth: 4, alignItems: 'center', marginTop: 10, ...shadow },
  hhN: { fontFamily: F.black, fontSize: 26 },
  h2: { fontFamily: F.black, fontSize: 17, color: C.ink, marginTop: 22, marginBottom: 4 },
  big: { fontFamily: F.black, fontSize: 17, color: C.ink },
  small: { fontFamily: F.regular, fontSize: 12, color: C.mute, marginTop: 8, textAlign: 'center' },
  table: { backgroundColor: C.card, borderRadius: 16, paddingHorizontal: 10, marginTop: 12, ...shadow },
  tr: { flexDirection: 'row', alignItems: 'center', paddingVertical: 10, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  th: { fontFamily: F.heavy, fontSize: 10, color: C.faint, letterSpacing: 0.8 },
  c: { flex: 1, alignItems: 'flex-end' },
  ch: { textAlign: 'right' },
  code: { fontFamily: F.black, color: C.red },
  t: { fontFamily: F.bold, fontSize: 12.5, color: C.ink, fontVariant: ['tabular-nums'] },
  p: { fontFamily: F.semi, fontSize: 11, color: C.mute, fontVariant: ['tabular-nums'] },
});
