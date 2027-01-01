/** Welcome (first launch): what the app gives you, and the free trial. Like the welcome on fan.rally-hub.app. */
import { Image, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { LinearGradient } from 'expo-linear-gradient';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../lib/store';
import { useMember } from '../lib/member';
import { C, F, shadow } from '../components/theme';
import { Button, StateBadge } from '../components/ui';

export const FEATURES: [keyof typeof Ionicons.glyphMap, string, string, string][] = [
  ['timer-outline', '#E10600', 'Stage countdown', 'Live countdown to the start of every stage'],
  ['list-outline', '#4F46E5', 'Start list', 'Every crew, car number and start time'],
  ['trophy-outline', '#D97706', 'Live results', 'Stage times and positions as cars finish'],
  ['notifications-outline', '#DB2777', 'Alerts', 'When your favourite crew finishes a stage'],
  ['navigate-outline', '#059669', 'Directions', 'Turn-by-turn directions to the venue'],
  ['star-outline', '#2563EB', 'Follow crews', 'Your crews stand out in every list'],
];

export default function Welcome() {
  const insets = useSafeAreaInsets();
  const { event } = useStore();
  const m = useMember();
  const days = m.plans?.trial_days ?? 10;
  const later = () => { m.markWelcomed(); router.back(); };
  const d = event ? new Date(event.date + 'T12:00:00') : null;

  return (
    <View style={{ flex: 1, backgroundColor: C.bg }}>
      <ScrollView contentContainerStyle={{ paddingBottom: 150 }}>
        <LinearGradient colors={[C.red, C.redDeep]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={[st.hero, { paddingTop: insets.top + 18 }]}>
          <View style={st.brand}>
            <Image source={require('../../assets/icon.png')} style={st.logo} />
            <Text style={st.brandTxt}>Rally Hub</Text>
            <View style={{ flex: 1 }} />
            <Text onPress={later} style={st.skip} accessibilityRole="button">Skip</Text>
          </View>
          <Text style={st.tag}>OFFICIAL LIVE TIMING & SPECTATOR GUIDE</Text>
          <Text style={st.h1}>Welcome to{'\n'}Rally Hub</Text>
          <Text style={st.lead}>Your live rally companion: follow every car, every stage and every result as it happens.</Text>
          {event && d ? (
            <View style={st.ev}>
              <View style={st.date}>
                <Text style={st.mon}>{d.toLocaleString('en-GB', { month: 'short' }).toUpperCase()}</Text>
                <Text style={st.day}>{d.getDate()}</Text>
              </View>
              <View style={{ flex: 1, gap: 4 }}>
                <Text style={st.evName} numberOfLines={2}>{event.name}</Text>
                <Text style={st.evSub} numberOfLines={1}>{event.date_text}{event.venue ? ' · ' + event.venue : ''}</Text>
                <StateBadge state={event.state} onDark />
              </View>
            </View>
          ) : null}
        </LinearGradient>

        <View style={st.trial}>
          <View style={st.gift}><Ionicons name="gift" size={22} color={C.red} /></View>
          <View style={{ flex: 1 }}>
            <Text style={st.trialTitle}>{days} days free</Text>
            <Text style={st.trialTxt}>Try everything free for {days} days. Just your name and phone number: no payment.</Text>
          </View>
        </View>

        <Text style={st.sec}>WHAT YOU GET</Text>
        <View style={{ paddingHorizontal: 16, gap: 10 }}>
          {FEATURES.map(([icon, color, t, x]) => (
            <View key={t} style={st.feat}>
              <View style={[st.featIcon, { backgroundColor: color + '18' }]}><Ionicons name={icon} size={22} color={color} /></View>
              <View style={{ flex: 1 }}>
                <Text style={st.featTitle}>{t}</Text>
                <Text style={st.featTxt}>{x}</Text>
              </View>
            </View>
          ))}
        </View>
      </ScrollView>

      <View style={[st.bottom, { paddingBottom: insets.bottom + 14 }]}>
        <Button title="Start my free trial" icon="arrow-forward" onPress={() => { m.markWelcomed(); router.replace('/plans'); }} />
        <Text onPress={later} style={st.later} accessibilityRole="button">Continue with the free version</Text>
      </View>
    </View>
  );
}

const st = StyleSheet.create({
  hero: { paddingHorizontal: 20, paddingBottom: 26, borderBottomLeftRadius: 30, borderBottomRightRadius: 30 },
  brand: { flexDirection: 'row', alignItems: 'center', gap: 10, marginBottom: 22 },
  logo: { width: 38, height: 38, borderRadius: 10, backgroundColor: '#fff' },
  brandTxt: { color: '#fff', fontFamily: F.heavy, fontSize: 18 },
  skip: { color: '#fff', fontFamily: F.bold, fontSize: 14, paddingHorizontal: 12, paddingVertical: 6, backgroundColor: 'rgba(255,255,255,0.18)', borderRadius: 999, overflow: 'hidden' },
  tag: { color: '#FFE1DE', fontFamily: F.heavy, fontSize: 11, letterSpacing: 1.4 },
  h1: { color: '#fff', fontFamily: F.black, fontSize: 36, lineHeight: 40, letterSpacing: -1, marginTop: 8 },
  lead: { color: '#FFE9E7', fontFamily: F.medium, fontSize: 15.5, lineHeight: 22, marginTop: 10 },
  ev: { flexDirection: 'row', gap: 14, alignItems: 'center', backgroundColor: 'rgba(0,0,0,0.16)', borderRadius: 18, padding: 14, marginTop: 20 },
  date: { width: 58, height: 62, borderRadius: 14, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' },
  mon: { color: C.red, fontFamily: F.heavy, fontSize: 12 },
  day: { color: C.ink, fontFamily: F.black, fontSize: 26, lineHeight: 30 },
  evName: { color: '#fff', fontFamily: F.heavy, fontSize: 16 },
  evSub: { color: '#FFE1DE', fontFamily: F.medium, fontSize: 13 },
  trial: { flexDirection: 'row', gap: 12, alignItems: 'center', backgroundColor: C.card, marginHorizontal: 16, marginTop: -18, borderRadius: 18, padding: 16, ...shadow },
  gift: { width: 46, height: 46, borderRadius: 23, backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center' },
  trialTitle: { fontFamily: F.black, fontSize: 18, color: C.ink },
  trialTxt: { fontFamily: F.regular, fontSize: 13.5, color: C.mute, marginTop: 2, lineHeight: 19 },
  sec: { fontFamily: F.heavy, color: C.mute, fontSize: 12, letterSpacing: 1.4, marginTop: 24, marginBottom: 10, paddingHorizontal: 20 },
  feat: { flexDirection: 'row', gap: 14, alignItems: 'center', backgroundColor: C.card, borderRadius: 16, padding: 14, ...shadow },
  featIcon: { width: 44, height: 44, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  featTitle: { fontFamily: F.bold, fontSize: 15.5, color: C.ink },
  featTxt: { fontFamily: F.regular, fontSize: 13, color: C.mute, marginTop: 2 },
  bottom: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: 'rgba(255,255,255,0.97)', paddingHorizontal: 16, paddingTop: 14, gap: 12, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  later: { textAlign: 'center', color: C.mute, fontFamily: F.bold, fontSize: 14, paddingVertical: 4 },
});
