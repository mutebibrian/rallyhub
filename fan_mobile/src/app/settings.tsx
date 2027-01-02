/** Settings: data use (low-data mode) and how often live screens update by themselves. */
import { Pressable, ScrollView, StyleSheet, Switch, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { setSettings, useSettings, type Updates } from '../lib/settings';
import { C, F, shadow } from '../components/theme';
import { SectionTitle } from '../components/ui';

const UPDATES: { key: Updates; title: string; text: string }[] = [
  { key: 'auto', title: 'Automatic', text: 'Live screens update on their own, every few seconds during a stage.' },
  { key: 'minute', title: 'Once a minute', text: 'Uses less data and battery. Pull down any time for the latest.' },
  { key: 'manual', title: 'Only when I pull down', text: 'Nothing updates by itself. Pull down on a screen to update it.' },
];

export default function SettingsScreen() {
  const s = useSettings();
  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingBottom: 40 }}>
      <SectionTitle>Data use</SectionTitle>
      <View style={st.card}>
        <View style={st.row}>
          <View style={[st.icon, { backgroundColor: '#0891B2' }]}><Ionicons name="cellular" size={18} color="#fff" /></View>
          <View style={{ flex: 1 }}>
            <Text style={st.title}>Low-data mode</Text>
            <Text style={st.text}>For weak signal or costly bundles. Photos and posters load only when you tap them, live screens update at most once a minute, and the offline copy refreshes every 30 minutes.</Text>
          </View>
          <Switch value={s.lowData} onValueChange={(v) => setSettings({ lowData: v })} trackColor={{ true: C.red, false: C.line }} thumbColor="#fff"
            accessibilityLabel="Low-data mode" />
        </View>
      </View>

      <SectionTitle>Live updates</SectionTitle>
      <View style={st.card}>
        {UPDATES.map((u, i) => {
          const on = s.updates === u.key;
          return (
            <Pressable key={u.key} onPress={() => setSettings({ updates: u.key })} style={[st.row, i > 0 && st.line]}
              accessibilityRole="radio" accessibilityState={{ checked: on }}>
              <Ionicons name={on ? 'radio-button-on' : 'radio-button-off'} size={22} color={on ? C.red : C.faint} />
              <View style={{ flex: 1 }}>
                <Text style={st.title}>{u.title}</Text>
                <Text style={st.text}>{u.text}</Text>
              </View>
            </Pressable>
          );
        })}
      </View>
      {s.lowData && s.updates === 'auto' ? <Text style={st.note}>Low-data mode is on, so live screens update at most once a minute.</Text> : null}
      <Text style={st.note}>Official results, announcements and safety messages are never slowed down by these settings when you open a screen: each screen loads the latest when you open it or pull down.</Text>
    </ScrollView>
  );
}

const st = StyleSheet.create({
  card: { backgroundColor: C.card, borderRadius: 18, paddingHorizontal: 14, ...shadow },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 13 },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  icon: { width: 36, height: 36, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  title: { fontFamily: F.bold, fontSize: 15, color: C.ink },
  text: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 2, lineHeight: 17 },
  note: { fontFamily: F.regular, fontSize: 12, color: C.mute, marginTop: 10, lineHeight: 17, paddingHorizontal: 4 },
});
