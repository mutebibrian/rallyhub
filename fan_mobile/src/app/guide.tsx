/** Spectator guide: every approved viewing point with parking, walk, access, facilities and a photo. Members only. */
import { Image, Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../lib/store';
import { useMember } from '../lib/member';
import { C, F, shadow } from '../components/theme';
import { Empty, Loading, Locked, OfflineNote } from '../components/ui';
import { Pill, useHub } from '../components/hub';
import Viewing from './viewing';

export default function Guide() {
  const { eventId } = useStore();
  const m = useMember();
  const d = useHub(m.isMember ? eventId : null);
  if (!m.isMember) {
    return <Locked title="The spectator guide is for fan members" text="Every approved viewing point: where to park, how long the walk is, which roads to use, toilets and food, and a photo of the place."
      cta={m.trialUsed ? 'See the fan packages' : 'Start my free trial'} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />;
  }
  if (!d.data) return d.error ? <Empty icon="cloud-offline-outline" title="Couldn't load the guide" /> : <Loading />;
  if (!d.data.spots.length) return <Viewing />;   // no detailed guide yet: the points from the spectator map
  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, gap: 12, paddingBottom: 40 }}
      refreshControl={<RefreshControl refreshing={d.refreshing} onRefresh={d.refresh} colors={[C.red]} />}>
      {d.cached ? <OfflineNote savedAt={d.savedAt} /> : null}
      <Text style={st.intro}>Approved viewing points. Get there early: access roads close before the first car. Stay in the official area and follow the marshals.</Text>
      {d.data.spots.map((s, i) => (
        <Pressable key={s.id} onPress={() => router.push({ pathname: '/spot/[id]', params: { id: String(s.id) } })} style={st.card} accessibilityRole="button">
          {s.photo ? <Image source={{ uri: s.photo }} style={st.photo} /> : null}
          <View style={{ padding: 14 }}>
            <View style={st.head}>
              <View style={st.num}><Text style={st.numTxt}>{i + 1}</Text></View>
              <View style={{ flex: 1 }}>
                <Text style={st.name}>{s.name}</Text>
                {s.stages.length ? <Text style={st.stages}>{s.stages.join(' · ')}{s.first_car ? `  ·  first car ${s.first_car}` : ''}</Text> : null}
              </View>
              <Ionicons name="chevron-forward" size={20} color={C.faint} />
            </View>
            <View style={st.pills}>
              {s.walk_min ? <Pill text={`${s.walk_min} min walk`} icon="walk" color={C.ink2} bg={C.bg} /> : null}
              {s.parking.note || s.parking.lat != null ? <Pill text="Parking" icon="car" color={C.blue} bg={C.blueSoft} /> : null}
              {s.facilities.slice(0, 3).map((f) => <Pill key={f.key} text={f.label} color={C.green} bg={C.greenSoft} />)}
              {s.facilities.length > 3 ? <Pill text={`+${s.facilities.length - 3}`} color={C.green} bg={C.greenSoft} /> : null}
            </View>
          </View>
        </Pressable>
      ))}
    </ScrollView>
  );
}

const st = StyleSheet.create({
  intro: { fontFamily: F.regular, fontSize: 13, color: C.mute, lineHeight: 18 },
  card: { backgroundColor: C.card, borderRadius: 18, overflow: 'hidden', ...shadow },
  photo: { width: '100%', height: 150, backgroundColor: C.line },
  head: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  num: { width: 30, height: 30, borderRadius: 15, backgroundColor: C.green, alignItems: 'center', justifyContent: 'center' },
  numTxt: { color: '#fff', fontFamily: F.black },
  name: { fontFamily: F.heavy, fontSize: 16, color: C.ink },
  stages: { fontFamily: F.bold, fontSize: 12.5, color: C.red, marginTop: 1 },
  pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 10 },
});
