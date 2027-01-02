/** Championship: standings tables (drivers, co-drivers, classes), previous winners and crew profiles. Free. */
import { useCallback, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { hub, hubKeys } from '../lib/api';
import { useData } from '../lib/useData';
import { C, F, podium, shadow } from '../components/theme';
import { Chips, Empty, Loading, OfflineNote } from '../components/ui';

export default function SeasonScreen() {
  const p = useLocalSearchParams<{ tab?: string }>();
  const loader = useCallback(() => hub.season(), []);
  const d = useData(hubKeys.season, loader);
  const [tab, setTab] = useState<string>(p.tab === 'winners' ? 'winners' : '');
  if (!d.data) return d.error ? <Empty icon="cloud-offline-outline" title="Couldn't load the championship" /> : <Loading />;
  const s = d.data;
  const tabs = [...s.tables.map((t) => ({ key: t.name, label: t.name })), { key: 'winners', label: 'Winners' }, { key: 'crews', label: 'Crews' }];
  const cur = tab || tabs[0].key;
  const table = s.tables.find((t) => t.name === cur);
  const profile = (name: string) => router.push({ pathname: '/profile', params: { name } });

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <Stack.Screen options={{ title: s.season ? `Championship ${s.season}` : 'Championship' }} />
      <Chips value={cur} onChange={setTab} items={tabs} label="Table" />
      <ScrollView contentContainerStyle={{ padding: 14, paddingTop: 4, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={d.refreshing} onRefresh={d.refresh} colors={[C.red]} />}>
        {d.cached ? <View style={{ marginHorizontal: -14 }}><OfflineNote savedAt={d.savedAt} /></View> : null}
        {table ? (
          <View style={st.card}>
            {table.rows.map((r, i) => (
              <Pressable key={r.pos + r.name} onPress={() => profile(r.name)} style={[st.row, i > 0 && st.line]} accessibilityRole="button">
                <Text style={[st.pos, { color: podium(r.pos) ?? C.ink }]}>{r.pos}</Text>
                <View style={{ flex: 1 }}>
                  <Text style={st.name}>{r.name}</Text>
                  {r.car ? <Text style={st.sub}>{r.car}{r.events ? ` · ${r.events} event${r.events > 1 ? 's' : ''}` : ''}</Text> : null}
                </View>
                <Text style={st.pts}>{r.points}</Text>
                <Text style={st.ptsLbl}>pts</Text>
              </Pressable>
            ))}
          </View>
        ) : cur === 'winners' ? (
          s.winners.length ? (
            <View style={st.card}>
              {s.winners.map((w, i) => (
                <Pressable key={i} onPress={() => profile(w.driver)} style={[st.row, i > 0 && st.line]}>
                  <Text style={st.year}>{w.year}</Text>
                  <View style={{ flex: 1 }}>
                    <Text style={st.name}>{w.event}</Text>
                    <Text style={st.sub}>{w.driver}{w.co_driver ? ` / ${w.co_driver}` : ''}{w.car ? ` · ${w.car}` : ''}</Text>
                  </View>
                  <Ionicons name="trophy" size={18} color={C.gold} />
                </Pressable>
              ))}
            </View>
          ) : <Empty icon="trophy-outline" title="No winners listed yet" />
        ) : cur === 'crews' ? (
          s.crews.length ? (
            <View style={st.card}>
              {s.crews.map((c, i) => (
                <Pressable key={c.name} onPress={() => profile(c.name)} style={[st.row, i > 0 && st.line]}>
                  <Ionicons name={c.role === 'co_driver' ? 'map' : 'person'} size={18} color={C.red} />
                  <View style={{ flex: 1 }}>
                    <Text style={st.name}>{c.name}</Text>
                    <Text style={st.sub}>{c.role === 'co_driver' ? 'Co-driver' : 'Driver'}{c.car ? ` · ${c.car}` : ''}</Text>
                  </View>
                  <Ionicons name="chevron-forward" size={18} color={C.faint} />
                </Pressable>
              ))}
            </View>
          ) : <Empty icon="people-outline" title="No crew profiles yet" text="Tap any name in the standings or results to see their Rally Hub history." />
        ) : <Empty icon="podium-outline" title="Standings not published yet" text="The championship standings appear here once the organisers publish them." />}
        {s.updated && table ? <Text style={st.foot}>Updated {s.updated.slice(0, 10)}. Official standings are published by the championship organisers.</Text> : null}
      </ScrollView>
    </View>
  );
}

const st = StyleSheet.create({
  card: { backgroundColor: C.card, borderRadius: 18, paddingHorizontal: 14, ...shadow },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12 },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  pos: { width: 28, fontFamily: F.black, fontSize: 17, fontVariant: ['tabular-nums'] },
  year: { width: 44, fontFamily: F.black, fontSize: 15, color: C.red },
  name: { fontFamily: F.bold, fontSize: 15, color: C.ink },
  sub: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 1 },
  pts: { fontFamily: F.black, fontSize: 17, color: C.ink, fontVariant: ['tabular-nums'] },
  ptsLbl: { fontFamily: F.semi, fontSize: 11, color: C.mute },
  foot: { fontFamily: F.regular, fontSize: 12, color: C.faint, marginTop: 14, textAlign: 'center' },
});
