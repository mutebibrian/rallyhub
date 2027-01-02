/** More: everything else in the app, in one list — rally day, watching safely, the championship, fans. */
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, type Href } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../../lib/store';
import { useMember } from '../../lib/member';
import { C, F, shadow } from '../../components/theme';
import { SectionTitle, TopBar } from '../../components/ui';

type Item = { icon: keyof typeof Ionicons.glyphMap; color: string; title: string; text: string; to: Href; members?: boolean };
const GROUPS: { title: string; items: Item[] }[] = [
  { title: 'Rally day', items: [
    { icon: 'list', color: '#4F46E5', title: 'Start list', text: 'Crews, start times and lanes', to: '/start-list', members: true },
    { icon: 'calendar', color: '#0891B2', title: 'Itinerary', text: 'Every stage and ceremony, live status', to: '/itinerary' },
    { icon: 'stopwatch', color: '#E10600', title: 'Split times', text: 'Fastest at every split, stage by stage', to: '/splits', members: true },
    { icon: 'git-compare', color: '#DB2777', title: 'Compare two crews', text: 'Stage by stage, who gained where', to: '/compare', members: true },
  ] },
  { title: 'Watching', items: [
    { icon: 'eye', color: '#16A34A', title: 'Spectator guide', text: 'Viewing points, parking, walk, facilities', to: '/guide', members: true },
    { icon: 'medkit', color: '#DC2626', title: 'Safety and emergency', text: 'Where to stand, who to call', to: '/safety' },
  ] },
  { title: 'Championship', items: [
    { icon: 'podium', color: '#CA8A04', title: 'Standings', text: 'Drivers, co-drivers and classes', to: '/season' },
    { icon: 'time', color: '#7C3AED', title: 'Previous winners', text: 'Who won before', to: { pathname: '/season', params: { tab: 'winners' } } },
  ] },
  { title: 'Fans', items: [
    { icon: 'people', color: '#EA580C', title: 'Fan zone', text: 'Polls, favourite driver, photo of the event', to: '/community' },
    { icon: 'notifications', color: '#DB2777', title: 'Alerts', text: 'What your phone tells you', to: '/alerts', members: true },
    { icon: 'card', color: '#7C3AED', title: 'Supporter card', text: 'QR card, partner offers', to: '/card', members: true },
    { icon: 'star', color: '#CA8A04', title: 'Fan packages', text: 'Plans and prices', to: '/plans' },
    { icon: 'flag', color: '#334155', title: 'Other events', text: 'Pick another rally', to: '/events' },
  ] },
  { title: 'App', items: [
    { icon: 'settings', color: '#475569', title: 'Settings', text: 'Low-data mode, how often screens update', to: '/settings' },
  ] },
];

export default function More() {
  const { event } = useStore();
  const m = useMember();
  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <TopBar title="More" subtitle={event?.name} />
      <ScrollView contentContainerStyle={{ padding: 14, paddingTop: 0, paddingBottom: 40 }}>
        {GROUPS.map((g) => (
          <View key={g.title}>
            <SectionTitle>{g.title}</SectionTitle>
            <View style={st.card}>
              {g.items.map((it, i) => (
                <Pressable key={it.title} onPress={() => router.push(it.to)} style={[st.row, i > 0 && st.line]} accessibilityRole="button">
                  <View style={[st.icon, { backgroundColor: it.color }]}><Ionicons name={it.icon} size={18} color="#fff" /></View>
                  <View style={{ flex: 1 }}>
                    <Text style={st.title}>{it.title}</Text>
                    <Text style={st.text}>{it.text}</Text>
                  </View>
                  {it.members && !m.isMember ? <Ionicons name="lock-closed" size={15} color={C.faint} /> : null}
                  <Ionicons name="chevron-forward" size={18} color={C.faint} />
                </Pressable>
              ))}
            </View>
          </View>
        ))}
      </ScrollView>
    </View>
  );
}

const st = StyleSheet.create({
  card: { backgroundColor: C.card, borderRadius: 18, paddingHorizontal: 14, ...shadow },
  row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12 },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  icon: { width: 36, height: 36, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  title: { fontFamily: F.bold, fontSize: 15, color: C.ink },
  text: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 1 },
});
