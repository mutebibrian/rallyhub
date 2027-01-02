/** Viewing points: where to watch each stage, when the first car comes, and directions. Members only. */
import { useCallback } from 'react';
import { FlatList, Linking, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, keys, type MapSpot } from '../lib/api';
import { useData } from '../lib/useData';
import { useStore } from '../lib/store';
import { useMember } from '../lib/member';
import { C, F, shadow } from '../components/theme';
import { Button, Empty, Loading, Locked, OfflineNote } from '../components/ui';

export default function Viewing() {
  const { eventId } = useStore();
  const m = useMember();
  const loader = useCallback(() => api.map(eventId as number), [eventId]);
  const md = useData(eventId && m.isMember ? keys.map(eventId) : null, eventId && m.isMember ? loader : null);

  if (!m.isMember) {
    return <Locked title="Viewing points are for fan members" text="The best places to watch every stage, when the first car arrives, and directions."
      cta={m.trialUsed ? 'See the fan packages' : 'Start my 10-day free trial'} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />;
  }
  if (!md.data) return md.error ? <Empty icon="cloud-offline-outline" title="Couldn't load the viewing points" /> : <Loading />;
  const d = md.data;
  const spots = d.spots.filter((s) => s.kind === 'view');
  const others = d.spots.filter((s) => s.kind !== 'view');
  const stagesOf = (s: MapSpot) => s.routes.map((i) => d.routes.find((r) => r.i === i)).filter((r) => !!r);

  return (
    <FlatList
      style={{ backgroundColor: C.bg }}
      contentContainerStyle={{ padding: 14, gap: 12, paddingBottom: 40 }}
      data={[...spots, ...others]}
      keyExtractor={(s, i) => s.name + i}
      ListHeaderComponent={<>{md.cached ? <OfflineNote savedAt={md.savedAt} /> : null}<Text style={st.intro}>Get there early: roads to the stages close before the first car. Stay behind the tape and follow the marshals.</Text></>}
      ListEmptyComponent={<Empty icon="eye-outline" title="No viewing points yet" text="They appear here when the organisers publish the spectator map." />}
      renderItem={({ item: s }) => {
        const n = spots.indexOf(s);
        const rs = stagesOf(s);
        return (
          <View style={st.card}>
            <View style={st.head}>
              {s.kind === 'view' ? <View style={st.num}><Text style={st.numTxt}>{n + 1}</Text></View>
                : <View style={[st.num, { backgroundColor: s.kind === 'service' ? '#7C3AED' : C.blue }]}><Ionicons name={s.kind === 'service' ? 'construct' : 'information'} size={15} color="#fff" /></View>}
              <View style={{ flex: 1 }}>
                <Text style={st.name}>{s.name}</Text>
                {s.km != null ? <Text style={st.sub}>{s.km < 0.1 ? 'Right by the stage road' : `${Math.round(s.km * 1000)} m from the stage road`}</Text> : null}
              </View>
            </View>
            {rs.map((r) => (
              <View key={r!.i} style={st.stage}>
                <Text style={st.codes}>{r!.codes.join(' / ')}</Text>
                <Text style={st.stName} numberOfLines={1}>{r!.name}</Text>
                <Text style={st.time}>{r!.stages.map((x) => x.time).filter(Boolean).join(' · ') || ''}</Text>
              </View>
            ))}
            {rs.length && rs.some((r) => r!.stages.some((x) => x.time)) ? <Text style={st.note}>Times are when the first car is due at the stage start.</Text> : null}
            {s.desc ? <Text style={st.desc}>{s.desc}</Text> : null}
            <View style={st.btns}>
              <Button title="Directions" icon="navigate" style={{ flex: 1 }}
                onPress={() => Linking.openURL(`https://www.google.com/maps/dir/?api=1&destination=${s.lat},${s.lng}`)} />
              <Button title="On the map" icon="map" kind="light" style={{ flex: 1 }}
                onPress={() => router.navigate({ pathname: '/map', params: { lat: String(s.lat), lng: String(s.lng) } })} />
            </View>
          </View>
        );
      }}
    />
  );
}

const st = StyleSheet.create({
  intro: { fontFamily: F.regular, fontSize: 13, color: C.mute, marginBottom: 2 },
  card: { backgroundColor: C.card, borderRadius: 16, padding: 14, ...shadow },
  head: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  num: { width: 30, height: 30, borderRadius: 15, backgroundColor: '#16A34A', alignItems: 'center', justifyContent: 'center' },
  numTxt: { color: '#fff', fontFamily: F.black, fontSize: 14 },
  name: { fontFamily: F.bold, fontSize: 16, color: C.ink },
  sub: { fontFamily: F.regular, fontSize: 12, color: C.mute, marginTop: 1 },
  stage: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 10 },
  codes: { fontFamily: F.black, fontSize: 11, color: C.red, backgroundColor: C.redSoft, paddingHorizontal: 7, paddingVertical: 3, borderRadius: 6, overflow: 'hidden' },
  stName: { fontFamily: F.medium, fontSize: 14, color: C.ink2, flex: 1 },
  time: { fontFamily: F.bold, fontSize: 14, color: C.ink, fontVariant: ['tabular-nums'] },
  note: { fontFamily: F.regular, fontSize: 11, color: C.faint, marginTop: 6 },
  desc: { fontFamily: F.regular, fontSize: 13, color: C.ink2, marginTop: 8 },
  btns: { flexDirection: 'row', gap: 10, marginTop: 12 },
});
