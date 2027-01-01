/** Fan packages: Per Rally, Monthly, Yearly, with a free trial first, then KCB Pay. Same packages and prices as fan.rally-hub.app. */
import { useEffect, useState } from 'react';
import { RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import { LinearGradient } from 'expo-linear-gradient';
import Ionicons from '@expo/vector-icons/Ionicons';
import { eat, ugx, useMember } from '../lib/member';
import { C, F, shadow } from '../components/theme';
import { Button, Empty, Loading } from '../components/ui';

const ORDER = ['rally', 'month', 'year'];

export default function PlansScreen() {
  const m = useMember();
  const { plans, loadPlans } = m;
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    loadPlans().then((p) => setFailed(!p)).catch(() => setFailed(true));
    // loads once when the screen opens
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const reload = async () => { setBusy(true); const p = await loadPlans(); setFailed(!p); setBusy(false); };
  if (!plans) return failed ? <Empty icon="cloud-offline-outline" title="Packages could not be loaded" text="Check your internet and try again." action={<Button title="Try again" icon="refresh" onPress={reload} />} /> : <Loading />;

  const trialOpen = !m.trialUsed && !m.isMember;
  const ended = m.trialUsed && !m.isMember;
  const until = m.active ? new Date(eat(m.active.expires_at)).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }) : '';

  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 16, paddingBottom: 40 }}
      refreshControl={<RefreshControl refreshing={busy} onRefresh={reload} colors={[C.red]} />}>
      <Text style={st.h1}>{ended ? 'Your free trial has ended' : m.isMember ? 'Your fan package' : 'Choose your fan package'}</Text>
      <Text style={st.lead}>
        {trialOpen ? `Try any package free for ${plans.trial_days} days. Just your name and phone number: no payment.`
          : ended ? 'Upgrade to keep live results, the start list and alerts. Pay securely with KCB Pay.'
          : m.onTrial ? `Your free trial ends in ${m.daysLeft} day${m.daysLeft === 1 ? '' : 's'} (${until}). Upgrade now so nothing stops.`
          : `Your package is on until ${until}. You can renew or upgrade any time.`}
      </Text>
      {plans.test ? <Text style={st.test}>Test mode: no money is taken. A package switches on straight away.</Text> : null}

      {m.pending ? (
        <View style={st.pending}>
          <Ionicons name="time-outline" size={20} color={C.amber} />
          <Text style={st.pendingTxt}>Payment {m.pending.ref} is waiting for KCB Pay.</Text>
          <Text onPress={() => router.push({ pathname: '/join', params: { plan: m.pending!.plan, mode: 'pay' } })} style={st.pendingLink}>Open</Text>
        </View>
      ) : null}

      {ORDER.filter((k) => plans.plans[k]).map((k) => {
        const p = plans.plans[k];
        const hi = k === 'month';
        const mine = m.active?.plan === k;
        return (
          <View key={k} style={[st.plan, hi && st.planHi]}>
            {hi ? <LinearGradient colors={[C.red, C.red2]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 0 }} style={st.ribbon}><Text style={st.ribbonTxt}>{p.badge || 'Most popular'}</Text></LinearGradient>
              : p.badge ? <View style={st.badge}><Text style={st.badgeTxt}>{p.badge}</Text></View> : null}
            <View style={st.planHead}>
              <Text style={st.planName}>{p.name}</Text>
              {mine ? <View style={st.mine}><Text style={st.mineTxt}>{m.onTrial ? 'ON TRIAL' : 'YOURS'}</Text></View> : null}
            </View>
            <Text style={st.price}>{ugx(p.price)} <Text style={st.period}>/ {p.period}</Text></Text>
            <View style={{ gap: 8, marginTop: 12, marginBottom: 16 }}>
              {p.benefits.map((b) => (
                <View key={b} style={st.benefit}>
                  <Ionicons name="checkmark-circle" size={18} color={C.green} />
                  <Text style={st.benefitTxt}>{b}</Text>
                </View>
              ))}
            </View>
            {trialOpen
              ? <Button title="Get a free trial" icon="gift-outline" onPress={() => router.push({ pathname: '/join', params: { plan: k, mode: 'trial' } })} />
              : <Button title={`${mine && !m.onTrial ? 'Renew' : 'Upgrade'} · ${ugx(p.price)}`} kind={hi ? 'red' : 'light'} onPress={() => router.push({ pathname: '/join', params: { plan: k, mode: 'pay' } })} />}
          </View>
        );
      })}
      <Text style={st.note}>Free without a package: {plans.free.join(', ').toLowerCase()}. No contract: a package simply ends when its time is up.</Text>
    </ScrollView>
  );
}

const st = StyleSheet.create({
  h1: { fontFamily: F.black, fontSize: 26, color: C.ink, letterSpacing: -0.6 },
  lead: { fontFamily: F.regular, fontSize: 14.5, color: C.mute, lineHeight: 21, marginTop: 6 },
  test: { fontFamily: F.semi, fontSize: 13, color: '#92400E', backgroundColor: C.amberSoft, padding: 10, borderRadius: 12, marginTop: 12, overflow: 'hidden' },
  pending: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: C.amberSoft, padding: 12, borderRadius: 14, marginTop: 14 },
  pendingTxt: { flex: 1, fontFamily: F.semi, color: '#92400E', fontSize: 13 },
  pendingLink: { fontFamily: F.heavy, color: C.red, fontSize: 14 },
  plan: { backgroundColor: C.card, borderRadius: 22, padding: 18, marginTop: 16, borderWidth: 1.5, borderColor: 'transparent', overflow: 'hidden', ...shadow },
  planHi: { borderColor: C.red },
  ribbon: { marginHorizontal: -18, marginTop: -18, marginBottom: 14, paddingVertical: 7, alignItems: 'center' },
  ribbonTxt: { color: '#fff', fontFamily: F.heavy, fontSize: 12, letterSpacing: 1, textTransform: 'uppercase' },
  badge: { alignSelf: 'flex-start', backgroundColor: C.greenSoft, borderRadius: 999, paddingHorizontal: 10, paddingVertical: 4, marginBottom: 10 },
  badgeTxt: { color: C.green, fontFamily: F.heavy, fontSize: 11.5 },
  planHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  planName: { fontFamily: F.heavy, fontSize: 19, color: C.ink },
  mine: { backgroundColor: C.ink, borderRadius: 6, paddingHorizontal: 7, paddingVertical: 2 },
  mineTxt: { color: '#fff', fontFamily: F.heavy, fontSize: 10, letterSpacing: 0.8 },
  price: { fontFamily: F.black, fontSize: 30, color: C.red, marginTop: 4, letterSpacing: -0.5 },
  period: { fontFamily: F.semi, fontSize: 14, color: C.mute },
  benefit: { flexDirection: 'row', gap: 8, alignItems: 'flex-start' },
  benefitTxt: { flex: 1, fontFamily: F.medium, fontSize: 14, color: C.ink2, lineHeight: 19 },
  note: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, textAlign: 'center', marginTop: 18, lineHeight: 18 },
});
