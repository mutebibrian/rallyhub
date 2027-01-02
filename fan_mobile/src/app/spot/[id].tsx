/** One viewing point in full: photo, directions from here, parking and walk, access roads, where to stand and where not. */
import { Linking, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { useStore } from '../../lib/store';
import { C, F } from '../../components/theme';
import { Button, Card, Empty, Loading, NetImage, OfflineNote } from '../../components/ui';
import { InfoRow, Pill, useHub } from '../../components/hub';

const maps = (dest: string, origin?: string, mode?: string) =>
  Linking.openURL(`https://www.google.com/maps/dir/?api=1&destination=${dest}${origin ? '&origin=' + origin : ''}${mode ? '&travelmode=' + mode : ''}`);

export default function SpotScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { eventId } = useStore();
  const d = useHub(eventId);
  if (!d.data) return d.error ? <Empty icon="cloud-offline-outline" title="Couldn't load" /> : <Loading />;
  const s = d.data.spots.find((x) => String(x.id) === String(id));
  if (!s) return <Empty icon="eye-off-outline" title="This viewing point is no longer listed" />;
  const here = s.lat != null && s.lng != null ? `${s.lat},${s.lng}` : '';
  const park = s.parking.lat != null && s.parking.lng != null ? `${s.parking.lat},${s.parking.lng}` : '';
  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ paddingBottom: 40 }}>
      {d.cached ? <OfflineNote savedAt={d.savedAt} /> : null}
      <Stack.Screen options={{ title: s.name }} />
      {s.photo ? <NetImage uri={s.photo} style={st.photo} label={s.name} /> : null}
      <View style={{ padding: 14 }}>
        <Text style={st.name}>{s.name}</Text>
        {s.stages.length ? <Text style={st.stages}>{s.stages.join(' · ')}{s.first_car ? `  ·  first car due ${s.first_car}` : ''}</Text> : null}
        {s.desc ? <Text style={st.desc}>{s.desc}</Text> : null}
        <View style={st.btns}>
          {park || here ? <Button title={park ? 'Drive to the parking' : 'Directions'} icon="navigate" style={{ flex: 1 }} onPress={() => maps(park || here)} /> : null}
          {here ? <Button title="On the map" icon="map" kind="light" style={{ flex: 1 }} onPress={() => router.navigate({ pathname: '/map', params: { lat: String(s.lat), lng: String(s.lng) } })} /> : null}
        </View>

        <Card style={{ marginTop: 14, paddingVertical: 2 }}>
          {s.parking.note || park ? <InfoRow icon="car" title="Parking" onPress={park ? () => maps(park) : undefined}>{s.parking.note || 'Tap for directions to the parking'}</InfoRow> : null}
          {s.walk_min || s.walk_m ? (
            <InfoRow icon="walk" title="Walk from the parking" line onPress={park && here ? () => maps(here, park, 'walking') : undefined}>
              {[s.walk_min ? `${s.walk_min} minutes` : '', s.walk_m ? `${s.walk_m} m` : ''].filter(Boolean).join(' · ')}
            </InfoRow>
          ) : null}
          {s.access ? <InfoRow icon="git-branch" title="Access roads" line>{s.access}</InfoRow> : null}
          {s.area ? <InfoRow icon="checkmark-circle" title="Official viewing area" line>{s.area}</InfoRow> : null}
          {s.contact.phone || s.contact.name ? (
            <InfoRow icon="call" title={s.contact.name || 'Marshal / event help'} line onPress={s.contact.phone ? () => Linking.openURL('tel:' + s.contact.phone.replace(/[^\d+]/g, '')) : undefined}>{s.contact.phone}</InfoRow>
          ) : null}
        </Card>

        {s.restricted ? (
          <View style={st.no}>
            <Text style={st.noTitle}>⛔ Do not stand here</Text>
            <Text style={st.noTxt}>{s.restricted}</Text>
          </View>
        ) : null}

        {s.facilities.length ? (
          <>
            <Text style={st.h}>Facilities</Text>
            <View style={st.pills}>{s.facilities.map((f) => <Pill key={f.key} text={f.label} color={C.green} bg={C.greenSoft} icon="checkmark" />)}</View>
          </>
        ) : null}
        <Text style={st.foot}>Updated {s.updated.slice(0, 16).replace('T', ' ')}. Follow the marshals: they can move spectators at any time.</Text>
      </View>
    </ScrollView>
  );
}

const st = StyleSheet.create({
  photo: { width: '100%', height: 220, backgroundColor: C.line },
  name: { fontFamily: F.black, fontSize: 22, color: C.ink },
  stages: { fontFamily: F.bold, fontSize: 13.5, color: C.red, marginTop: 2 },
  desc: { fontFamily: F.regular, fontSize: 14, color: C.ink2, marginTop: 8, lineHeight: 20 },
  btns: { flexDirection: 'row', gap: 10, marginTop: 14 },
  no: { backgroundColor: C.redSoft, borderRadius: 16, padding: 14, marginTop: 12, borderWidth: 1, borderColor: '#FBCACA' },
  noTitle: { fontFamily: F.heavy, color: '#7F1D1D', fontSize: 14.5 },
  noTxt: { fontFamily: F.regular, color: '#7F1D1D', marginTop: 4, lineHeight: 19 },
  h: { fontFamily: F.heavy, fontSize: 15, color: C.ink, marginTop: 18, marginBottom: 8 },
  pills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  foot: { fontFamily: F.regular, fontSize: 12, color: C.faint, marginTop: 18 },
});
