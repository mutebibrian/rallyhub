/** Supporter card: proof of the fan's package for partner discounts. Partners scan the QR code. */
import { useEffect } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { LinearGradient } from 'expo-linear-gradient';
import QRCode from 'react-native-qrcode-svg';
import Ionicons from '@expo/vector-icons/Ionicons';
import { eat, useMember } from '../lib/member';
import { C, F, shadow } from '../components/theme';
import { Empty, Locked } from '../components/ui';

export default function Card() {
  const m = useMember();
  const { loadPlans } = m;
  useEffect(() => { loadPlans(); }, [loadPlans]);

  if (!m.isMember || !m.active) {
    return <Locked title="Your supporter card" text="Fan members get a Rally Hub supporter card with partner discounts."
      cta={m.trialUsed ? 'See the fan packages' : 'Start my 10-day free trial'} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />;
  }
  const a = m.active;
  const planName = m.plans?.plans[a.plan]?.name ?? a.plan;
  const until = new Date(eat(a.expires_at)).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
  const yearly = a.plan === 'year' && !m.onTrial;
  const url = 'https://tracking.rally-hub.app/member_check.php?ref=' + a.ref;
  const partners = m.plans?.partners ?? [];

  return (
    <ScrollView style={{ backgroundColor: C.bg }} contentContainerStyle={{ padding: 16, paddingBottom: 40 }}>
      <LinearGradient colors={yearly ? ['#0F172A', '#1E293B'] : ['#E10600', '#9F0400']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={st.card}>
        <View style={st.row}>
          <Text style={st.brand}>RALLY HUB</Text>
          <View style={[st.badge, yearly && { backgroundColor: '#FACC15' }]}>
            <Text style={[st.badgeTxt, yearly && { color: '#0F172A' }]}>{yearly ? '★ SUPPORTER' : m.onTrial ? 'FREE TRIAL' : 'FAN MEMBER'}</Text>
          </View>
        </View>
        <Text style={st.name} numberOfLines={1}>{m.contact.name || 'Rally Hub fan'}</Text>
        <Text style={st.plan}>{planName} · valid until {until}</Text>
        <View style={st.qrBox}><QRCode value={url} size={170} backgroundColor="#fff" color="#0F172A" /></View>
        <Text style={st.ref}>{a.ref}</Text>
      </LinearGradient>
      <Text style={st.help}>Show this card at partner outlets. They scan the code to check your package.</Text>

      <Text style={st.h}>Partner offers</Text>
      {partners.length ? partners.map((p) => (
        <View key={p.name} style={st.offer}>
          <View style={st.offIco}><Ionicons name="pricetag" size={18} color={C.red} /></View>
          <View style={{ flex: 1 }}>
            <Text style={st.offName}>{p.name}</Text>
            <Text style={st.offTxt}>{p.offer}</Text>
            {p.where ? <Text style={st.offWhere}>{p.where}</Text> : null}
          </View>
        </View>
      )) : <Empty icon="pricetags-outline" title="Partner offers are coming" text="Fuel, food and merchandise discounts will show here as partners join." />}
    </ScrollView>
  );
}

const st = StyleSheet.create({
  card: { borderRadius: 22, padding: 20, alignItems: 'center', ...shadow },
  row: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', alignSelf: 'stretch' },
  brand: { color: '#fff', fontFamily: F.black, fontSize: 16, letterSpacing: 2 },
  badge: { backgroundColor: 'rgba(255,255,255,0.2)', paddingHorizontal: 9, paddingVertical: 4, borderRadius: 8 },
  badgeTxt: { color: '#fff', fontFamily: F.black, fontSize: 11, letterSpacing: 1 },
  name: { color: '#fff', fontFamily: F.black, fontSize: 24, marginTop: 18, alignSelf: 'stretch' },
  plan: { color: 'rgba(255,255,255,0.85)', fontFamily: F.semi, fontSize: 14, marginTop: 2, alignSelf: 'stretch' },
  qrBox: { backgroundColor: '#fff', padding: 14, borderRadius: 16, marginTop: 18 },
  ref: { color: 'rgba(255,255,255,0.85)', fontFamily: F.bold, fontSize: 13, letterSpacing: 2, marginTop: 10 },
  help: { fontFamily: F.regular, fontSize: 13, color: C.mute, textAlign: 'center', marginTop: 12 },
  h: { fontFamily: F.black, fontSize: 17, color: C.ink, marginTop: 24, marginBottom: 10 },
  offer: { flexDirection: 'row', gap: 12, backgroundColor: C.card, borderRadius: 14, padding: 14, marginBottom: 10, ...shadow },
  offIco: { width: 36, height: 36, borderRadius: 10, backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center' },
  offName: { fontFamily: F.bold, fontSize: 15, color: C.ink },
  offTxt: { fontFamily: F.semi, fontSize: 14, color: C.red, marginTop: 2 },
  offWhere: { fontFamily: F.regular, fontSize: 12, color: C.mute, marginTop: 2 },
});
