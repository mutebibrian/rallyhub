/** Safety and emergency information: how to watch safely, who to call, where medical help is. Free for everyone. */
import { Linking, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../lib/store';
import { C, F } from '../components/theme';
import { Button, Card, Empty, Loading, SectionTitle, OfflineNote } from '../components/ui';
import { InfoRow, useHub, when } from '../components/hub';

const call = (p: string) => Linking.openURL('tel:' + p.replace(/[^\d+]/g, ''));

export default function SafetyScreen() {
  const { eventId } = useStore();
  const d = useHub(eventId);
  if (!d.data) return d.error ? <Empty icon="cloud-offline-outline" title="Couldn't load" text="In an emergency call 999 or 112." /> : <Loading />;
  const s = d.data.safety;
  const closures = d.data.posts.filter((p) => ['closure', 'cancel', 'safety'].includes(p.kind));
  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingBottom: 40 }}
      refreshControl={<RefreshControl refreshing={d.refreshing} onRefresh={d.refresh} colors={[C.red]} />}>
      {d.cached ? <OfflineNote savedAt={d.savedAt} /> : null}
      <View style={st.sos}>
        <Ionicons name="call" size={22} color="#fff" />
        <View style={{ flex: 1 }}>
          <Text style={st.sosTitle}>Emergency</Text>
          <Text style={st.sosTxt}>Call 999 or 112, then tell the nearest marshal.</Text>
        </View>
        <Text style={st.sosBtn} onPress={() => call('112')}>CALL 112</Text>
      </View>
      {s.control?.phone ? (
        <View style={{ marginTop: 10 }}><Button title={`Call ${s.control.name || 'Rally Control'} · ${s.control.phone}`} icon="radio" onPress={() => call(s.control!.phone)} /></View>
      ) : null}

      {closures.length ? (
        <>
          <SectionTitle>Stage closures and safety notices</SectionTitle>
          {closures.map((p) => (
            <Card key={p.id} style={st.closure}>
              <Text style={st.closureLbl}>{p.label.toUpperCase()} · {when(p.at)}</Text>
              <Text style={st.closureTitle}>{p.title}</Text>
              {p.body ? <Text style={st.closureTxt}>{p.body}</Text> : null}
            </Card>
          ))}
        </>
      ) : null}

      <SectionTitle>Watching safely</SectionTitle>
      <Card>
        {s.instructions.map((t, i) => (
          <View key={i} style={st.rule}>
            <Ionicons name="shield-checkmark" size={17} color={C.green} />
            <Text style={st.ruleTxt}>{t}</Text>
          </View>
        ))}
        <Text style={st.link} onPress={() => router.push('/guide')}>See the approved viewing points →</Text>
      </Card>

      {s.emergency.length ? (
        <>
          <SectionTitle>Emergency contacts</SectionTitle>
          <Card style={{ paddingVertical: 2 }}>
            {s.emergency.map((e, i) => (
              <InfoRow key={i} icon="call" title={`${e.role}${e.name ? ' · ' + e.name : ''}`} line={i > 0} onPress={e.phone ? () => call(e.phone) : undefined}>{e.phone}</InfoRow>
            ))}
          </Card>
        </>
      ) : null}

      {s.medical.length ? (
        <>
          <SectionTitle>Medical help</SectionTitle>
          <Card style={{ paddingVertical: 2 }}>
            {s.medical.map((m, i) => (
              <InfoRow key={i} icon="medkit" title={m.name} line={i > 0}
                onPress={m.lat != null && m.lng != null ? () => Linking.openURL(`https://www.google.com/maps/dir/?api=1&destination=${m.lat},${m.lng}`) : m.phone ? () => call(m.phone) : undefined}>
                {[m.note, m.phone, m.lat != null ? 'Tap for directions' : ''].filter(Boolean).join(' · ')}
              </InfoRow>
            ))}
          </Card>
        </>
      ) : null}
      {!s.official ? <Text style={st.foot}>General rally safety advice. The organisers add this event’s contacts and medical points here.</Text> : null}
    </ScrollView>
  );
}

const st = StyleSheet.create({
  sos: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: C.red, borderRadius: 18, padding: 16 },
  sosTitle: { color: '#fff', fontFamily: F.black, fontSize: 17 },
  sosTxt: { color: '#FFE4E1', fontFamily: F.semi, fontSize: 13, marginTop: 2 },
  sosBtn: { color: C.red, backgroundColor: '#fff', fontFamily: F.black, paddingHorizontal: 12, paddingVertical: 8, borderRadius: 10, overflow: 'hidden' },
  closure: { backgroundColor: C.redSoft, marginBottom: 8, borderWidth: 1, borderColor: '#FBCACA' },
  closureLbl: { fontFamily: F.heavy, fontSize: 11, color: C.red, letterSpacing: 0.8 },
  closureTitle: { fontFamily: F.heavy, fontSize: 15, color: '#7F1D1D', marginTop: 4 },
  closureTxt: { fontFamily: F.regular, fontSize: 13.5, color: '#7F1D1D', marginTop: 3, lineHeight: 19 },
  rule: { flexDirection: 'row', gap: 10, paddingVertical: 7, alignItems: 'flex-start' },
  ruleTxt: { flex: 1, fontFamily: F.regular, fontSize: 14, color: C.ink2, lineHeight: 20 },
  link: { fontFamily: F.bold, color: C.red, marginTop: 8 },
  foot: { fontFamily: F.regular, fontSize: 12, color: C.faint, marginTop: 14, textAlign: 'center' },
});
