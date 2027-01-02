/** A driver's or co-driver's profile: bio, career numbers, championship place and every Rally Hub event they did. */
import { useCallback } from 'react';
import { Image, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Stack, useLocalSearchParams } from 'expo-router';
import { hub, hubKeys } from '../lib/api';
import { useData } from '../lib/useData';
import { useStore } from '../lib/store';
import { flag } from '../lib/format';
import { C, F, podium, shadow } from '../components/theme';
import { Card, Empty, Loading, SectionTitle, OfflineNote } from '../components/ui';

export default function Profile() {
  const { name = '' } = useLocalSearchParams<{ name: string }>();
  const { setEventId } = useStore();
  const loader = useCallback(() => hub.crew(name), [name]);
  const d = useData(name ? hubKeys.crew(name) : null, name ? loader : null);
  if (!d.data) return d.error ? <Empty icon="cloud-offline-outline" title="Couldn't load this profile" /> : <Loading />;
  const p = d.data;
  const car = p.career; const rh = p.in_rally_hub;
  const career = car.starts != null || car.wins != null || car.podiums != null || car.titles != null;   // numbers given by the organisers
  const n = (v: number | null) => (v == null ? '–' : String(v));
  const stats: [string, string][] = career
    ? [['Starts', n(car.starts)], ['Wins', n(car.wins)], ['Podiums', n(car.podiums)], ...(car.titles ? [['Titles', String(car.titles)] as [string, string]] : [])]
    : [['Starts', String(rh.starts)], ['Wins', String(rh.wins)], ['Podiums', String(rh.podiums)], ...(rh.stage_wins != null ? [['Stage wins', String(rh.stage_wins)] as [string, string]] : [])];
  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingBottom: 40 }}>
      {d.cached ? <OfflineNote savedAt={d.savedAt} /> : null}
      <Stack.Screen options={{ title: p.name }} />
      <Card style={st.head}>
        {p.photo ? <Image source={{ uri: p.photo }} style={st.photo} /> : <View style={[st.photo, st.ph]}><Text style={st.init}>{p.name.split(' ').map((w) => w[0]).slice(0, 2).join('')}</Text></View>}
        <View style={{ flex: 1 }}>
          <Text style={st.name}>{flag(p.nat) ? flag(p.nat) + ' ' : ''}{p.name}</Text>
          <Text style={st.role}>{p.role === 'co_driver' ? 'Co-driver' : 'Driver'}{p.car ? ` · ${p.car}` : ''}</Text>
          {p.team ? <Text style={st.sub}>{p.team}</Text> : null}
          {p.since ? <Text style={st.sub}>Competing since {p.since}</Text> : null}
        </View>
      </Card>
      {p.champ ? (
        <Card style={st.champ}>
          <Text style={st.champPos}>P{p.champ.pos}</Text>
          <Text style={st.champTxt}>{p.champ.table} championship {p.champ.season} · {p.champ.points} points</Text>
        </Card>
      ) : null}
      <View style={st.stats}>
        {stats.map(([l, v]) => (
          <View key={l} style={st.stat}><Text style={st.statVal}>{v}</Text><Text style={st.statLbl}>{l}</Text></View>
        ))}
      </View>
      <Text style={st.note}>{career ? 'Whole career, as given by the organisers.' : 'Counted from events timed by Rally Hub.'}</Text>
      {p.bio ? <><SectionTitle>About</SectionTitle><Card><Text style={st.bio}>{p.bio}</Text></Card></> : null}
      <SectionTitle>Events with Rally Hub</SectionTitle>
      {p.history.length ? (
        <Text style={[st.note, { marginTop: 0, marginBottom: 8 }]}>
          {rh.starts} event{rh.starts === 1 ? '' : 's'} · {rh.wins} win{rh.wins === 1 ? '' : 's'} · {rh.podiums} podium{rh.podiums === 1 ? '' : 's'}{rh.stage_wins != null ? ` · ${rh.stage_wins} stage win${rh.stage_wins === 1 ? '' : 's'}` : ''}{rh.best ? ` · best P${rh.best}` : ''}
        </Text>
      ) : null}
      {p.history.length ? (
        <Card style={{ paddingVertical: 2 }}>
          {p.history.map((h, i) => (
            <Pressable key={h.event_id} onPress={() => setEventId(h.event_id)} style={[st.row, i > 0 && st.line]}>
              <Text style={[st.pos, { color: h.out ? C.red : podium(h.pos) ?? C.ink }]}>{h.out ? 'DNF' : h.pos ? `P${h.pos}` : '–'}</Text>
              <View style={{ flex: 1 }}>
                <Text style={st.ev}>{h.event}</Text>
                <Text style={st.sub}>{h.date.slice(0, 10)} · #{h.car} {h.vehicle}{h.of ? ` · of ${h.of}` : ''}{h.stage_wins ? ` · ${h.stage_wins} stage win${h.stage_wins === 1 ? '' : 's'}` : ''}</Text>
              </View>
            </Pressable>
          ))}
        </Card>
      ) : <Text style={st.note}>No events timed by Rally Hub yet.</Text>}
    </ScrollView>
  );
}

const st = StyleSheet.create({
  head: { flexDirection: 'row', gap: 14, alignItems: 'center' },
  photo: { width: 76, height: 76, borderRadius: 38, backgroundColor: C.line },
  ph: { backgroundColor: C.red, alignItems: 'center', justifyContent: 'center' },
  init: { color: '#fff', fontFamily: F.black, fontSize: 26 },
  name: { fontFamily: F.black, fontSize: 20, color: C.ink },
  role: { fontFamily: F.bold, fontSize: 13.5, color: C.red, marginTop: 2 },
  sub: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 2 },
  champ: { marginTop: 10, flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: '#EEF0FF' },
  champPos: { fontFamily: F.black, fontSize: 24, color: C.violet },
  champTxt: { flex: 1, fontFamily: F.bold, fontSize: 13.5, color: C.ink2 },
  stats: { flexDirection: 'row', gap: 8, marginTop: 10 },
  stat: { flex: 1, backgroundColor: C.card, borderRadius: 14, paddingVertical: 12, alignItems: 'center', borderTopWidth: 3, borderTopColor: C.red, ...shadow },
  statVal: { fontFamily: F.black, fontSize: 20, color: C.ink },
  statLbl: { fontFamily: F.bold, fontSize: 10.5, color: C.mute, textTransform: 'uppercase', letterSpacing: 1, marginTop: 2 },
  note: { fontFamily: F.regular, fontSize: 12, color: C.faint, marginTop: 8 },
  bio: { fontFamily: F.regular, fontSize: 14, color: C.ink2, lineHeight: 20 },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 11 },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  pos: { width: 42, fontFamily: F.black, fontSize: 15 },
  ev: { fontFamily: F.bold, fontSize: 14, color: C.ink },
});
