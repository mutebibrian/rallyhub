/**
 * Join: name + phone, then either the free trial starts, or KCB Pay details to pay (with a button to check the payment).
 * ?plan=rally|month|year &mode=trial|pay
 */
import { useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import * as Clipboard from 'expo-clipboard';
import Ionicons from '@expo/vector-icons/Ionicons';
import { eat, ugx, useMember, validPhone } from '../lib/member';
import { useStore } from '../lib/store';
import { C, F, shadow } from '../components/theme';
import { Button } from '../components/ui';

export default function Join() {
  const { plan = 'month', mode = 'trial' } = useLocalSearchParams<{ plan?: string; mode?: string }>();
  const m = useMember();
  const { eventId, event } = useStore();
  const p = m.plans?.plans[plan];
  const [name, setName] = useState(m.contact.name);
  const [phone, setPhone] = useState(m.contact.phone);
  const [err, setErr] = useState('');
  const [busy, setBusy] = useState(false);
  const [done, setDone] = useState<'trial' | 'paid' | null>(null);
  const [checkMsg, setCheckMsg] = useState('');
  const [trialEnd] = useState(() => Date.now() + (m.plans?.trial_days ?? 10) * 864e5);
  const trial = mode === 'trial';
  const days = m.plans?.trial_days ?? 10;
  const pay = !trial && m.pending && m.pending.plan === plan ? m.pending : null;

  if (!p) return <View style={st.fill} />;

  const submit = async () => {
    setErr('');
    if (name.trim().length < 2) { setErr('Enter your name.'); return; }
    if (!validPhone(phone)) { setErr('Enter a Ugandan mobile number, e.g. 0772 123456.'); return; }
    setBusy(true);
    try {
      if (trial) { await m.startTrial(plan, { name: name.trim(), phone: phone.trim() }, eventId); setDone('trial'); }
      else { const r = await m.subscribe(plan, { name: name.trim(), phone: phone.trim() }, eventId); if (r.paid) setDone('paid'); }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Something went wrong. Try again.');
    } finally {
      setBusy(false);
    }
  };

  const check = async () => {
    setBusy(true); setCheckMsg('');
    const r = await m.checkPayment();
    setBusy(false);
    if (r === 'paid') setDone('paid');
    else setCheckMsg(r === 'pending' ? 'We have not seen this payment yet. It can take a few minutes; try again shortly.' : 'No connection. Try again.');
  };

  if (done) {
    const until = m.active ? new Date(eat(m.active.expires_at)).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }) : '';
    return (
      <View style={[st.fill, st.doneWrap]}>
        <View style={st.doneIcon}><Ionicons name="checkmark" size={44} color="#fff" /></View>
        <Text style={st.doneTitle}>{done === 'trial' ? 'Your free trial is on!' : 'Payment received!'}</Text>
        <Text style={st.doneTxt}>{p.name} is on{until ? ` until ${until}` : ''}. Live results, the start list and alerts are open for you.</Text>
        <Button title="Let's go" icon="flag" onPress={() => router.dismissTo('/')} style={{ alignSelf: 'stretch', marginTop: 10 }} />
      </View>
    );
  }

  return (
    <KeyboardAvoidingView style={st.fill} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <Text style={st.h1}>{trial ? 'Free trial: ' : 'Subscribe: '}<Text style={{ color: C.red }}>{p.name}</Text></Text>
        <Text style={st.lead}>{trial
          ? `Free for ${days} days, until ${new Date(trialEnd).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' })}. No payment.`
          : `${ugx(p.price)} for ${plan === 'rally' ? (event?.name ?? 'one rally') : p.period}. Paid with KCB Pay: USSD, the KCB app or mobile money.`}</Text>

        {pay ? (
          <View style={st.card}>
            <View style={st.kcbHead}>
              <View style={st.kcbLogo}><Text style={st.kcbLogoTxt}>KCB</Text></View>
              <View style={{ flex: 1 }}>
                <Text style={st.cardTitle}>Pay with KCB Pay</Text>
                <Text style={st.cardSub}>Your package starts as soon as the payment is confirmed.</Text>
              </View>
            </View>
            <Step n={1} text={`Dial ${pay.kcb.ussd} or open the KCB app, and choose Pay merchant.`} />
            <Copy label="Merchant code" value={pay.kcb.merchant_code} />
            <Copy label="Amount" value={String(pay.kcb.amount)} shown={ugx(pay.kcb.amount)} />
            <Copy label="Reference" value={pay.kcb.reference} />
            <Step n={2} text="Enter the reference exactly as shown, then confirm with your PIN." />
            <Step n={3} text="Come back here and tap the button below." />
            {checkMsg ? <Text style={st.err}>{checkMsg}</Text> : null}
            <Button title={busy ? 'Checking…' : 'I have paid · check'} icon="refresh" disabled={busy} onPress={check} style={{ marginTop: 8 }} />
          </View>
        ) : (
          <View style={st.card}>
            {!trial ? (
              <View style={st.sum}><Text style={st.sumName}>{p.name} · {plan === 'rally' ? 'one rally' : p.period}</Text><Text style={st.sumPrice}>{ugx(p.price)}</Text></View>
            ) : null}
            <Text style={st.label}>Your name</Text>
            <TextInput value={name} onChangeText={(t) => { setName(t); setErr(''); }} style={st.input} placeholder="Full name" placeholderTextColor={C.faint}
              autoComplete="name" textContentType="name" maxLength={80} returnKeyType="next" />
            <Text style={st.label}>Your phone number</Text>
            <TextInput value={phone} onChangeText={(t) => { setPhone(t); setErr(''); }} style={st.input} placeholder="07XX XXX XXX" placeholderTextColor={C.faint}
              keyboardType="phone-pad" autoComplete="tel" textContentType="telephoneNumber" maxLength={16} onSubmitEditing={submit} />
            {!trial ? (
              <>
                <Text style={st.label}>Pay with</Text>
                <View style={st.method}>
                  <View style={st.kcbLogo}><Text style={st.kcbLogoTxt}>KCB</Text></View>
                  <View style={{ flex: 1 }}>
                    <Text style={st.methodName}>KCB Pay</Text>
                    <Text style={st.methodSub}>USSD, the KCB app, MTN or Airtel mobile money, or card</Text>
                  </View>
                  <Ionicons name="checkmark-circle" size={22} color="#0B7A3E" />
                </View>
              </>
            ) : null}
            {err ? <Text style={st.err}>{err}</Text> : null}
            <Button title={busy ? 'Please wait…' : trial ? 'Start my free trial' : `Pay ${ugx(p.price)} with KCB Pay`} icon={trial ? 'gift' : 'card'} disabled={busy} onPress={submit} style={{ marginTop: 14 }} />
            <Text style={st.note}>We use your number only for Rally Hub race updates and offers. We never share it.</Text>
          </View>
        )}
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

function Step({ n, text }: { n: number; text: string }) {
  return (
    <View style={st.step}>
      <View style={st.stepN}><Text style={st.stepNTxt}>{n}</Text></View>
      <Text style={st.stepTxt}>{text}</Text>
    </View>
  );
}

function Copy({ label, value, shown }: { label: string; value: string; shown?: string }) {
  const [ok, setOk] = useState(false);
  return (
    <Pressable onPress={() => { Clipboard.setStringAsync(value).then(() => { setOk(true); setTimeout(() => setOk(false), 1500); }).catch(() => {}); }} style={st.copy} accessibilityRole="button" accessibilityLabel={`Copy ${label}`}>
      <View style={{ flex: 1 }}>
        <Text style={st.copyLbl}>{label}</Text>
        <Text style={st.copyVal} selectable>{shown ?? value}</Text>
      </View>
      <Ionicons name={ok ? 'checkmark-circle' : 'copy-outline'} size={20} color={ok ? C.green : C.mute} />
    </Pressable>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  h1: { fontFamily: F.black, fontSize: 26, color: C.ink, letterSpacing: -0.6 },
  lead: { fontFamily: F.regular, fontSize: 14.5, color: C.mute, lineHeight: 21, marginTop: 6 },
  card: { backgroundColor: C.card, borderRadius: 20, padding: 16, marginTop: 16, ...shadow },
  cardTitle: { fontFamily: F.heavy, fontSize: 16, color: C.ink },
  cardSub: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 2 },
  sum: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', backgroundColor: C.bg, borderRadius: 12, padding: 12, marginBottom: 4 },
  sumName: { fontFamily: F.bold, color: C.ink, fontSize: 14 },
  sumPrice: { fontFamily: F.black, color: C.red, fontSize: 16 },
  label: { fontFamily: F.bold, color: C.ink2, fontSize: 13.5, marginTop: 12, marginBottom: 6 },
  input: { fontFamily: F.semi, fontSize: 16, color: C.ink, borderWidth: 1.5, borderColor: C.line, borderRadius: 12, paddingHorizontal: 14, paddingVertical: 12, backgroundColor: '#FBFBFD' },
  err: { fontFamily: F.semi, color: C.red, fontSize: 13.5, marginTop: 10, lineHeight: 19 },
  note: { fontFamily: F.regular, color: C.mute, fontSize: 12, textAlign: 'center', marginTop: 12, lineHeight: 17 },
  method: { flexDirection: 'row', alignItems: 'center', gap: 12, borderWidth: 2, borderColor: '#0B7A3E', backgroundColor: '#ECF8F1', borderRadius: 14, padding: 12 },
  methodName: { fontFamily: F.bold, fontSize: 15, color: C.ink },
  methodSub: { fontFamily: F.regular, fontSize: 12, color: C.mute, marginTop: 2 },
  kcbHead: { flexDirection: 'row', alignItems: 'center', gap: 12, marginBottom: 8 },
  kcbLogo: { width: 52, height: 40, borderRadius: 8, backgroundColor: '#0B7A3E', alignItems: 'center', justifyContent: 'center' },
  kcbLogoTxt: { color: '#fff', fontFamily: F.black, fontSize: 15 },
  step: { flexDirection: 'row', gap: 10, alignItems: 'flex-start', marginTop: 12 },
  stepN: { width: 24, height: 24, borderRadius: 12, backgroundColor: C.red, alignItems: 'center', justifyContent: 'center' },
  stepNTxt: { color: '#fff', fontFamily: F.heavy, fontSize: 12.5 },
  stepTxt: { flex: 1, fontFamily: F.medium, color: C.ink2, fontSize: 14, lineHeight: 20 },
  copy: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: C.bg, borderRadius: 12, padding: 12, marginTop: 8, marginLeft: 34 },
  copyLbl: { fontFamily: F.semi, color: C.mute, fontSize: 11.5 },
  copyVal: { fontFamily: F.black, color: C.ink, fontSize: 17, marginTop: 1, letterSpacing: 0.5 },
  doneWrap: { alignItems: 'center', justifyContent: 'center', padding: 28, gap: 10 },
  doneIcon: { width: 86, height: 86, borderRadius: 43, backgroundColor: C.green, alignItems: 'center', justifyContent: 'center', marginBottom: 8 },
  doneTitle: { fontFamily: F.black, fontSize: 26, color: C.ink, textAlign: 'center' },
  doneTxt: { fontFamily: F.regular, fontSize: 15, color: C.mute, textAlign: 'center', lineHeight: 22 },
});
