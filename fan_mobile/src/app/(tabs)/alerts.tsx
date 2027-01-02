/** Alerts: phone notifications for the open event — race updates and car times (all cars or the ones you follow). */
import { useEffect, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, Switch, Text, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../../lib/store';
import { alertsAvailable, defaultPrefs, friendlyError, loadPrefs, savePrefs, type AlertPrefs } from '../../lib/push';
import { C, F } from '../../components/theme';
import { Button, Card, CarNo, Locked, SectionTitle, TopBar } from '../../components/ui';
import { useMember } from '../../lib/member';

export default function AlertsScreen() {
  const { eventId, event, following, toggleFollow } = useStore();
  const mem = useMember();
  const [prefs, setPrefs] = useState<AlertPrefs>(defaultPrefs);
  const [saved, setSaved] = useState<AlertPrefs>(defaultPrefs);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState<{ ev: number; ok: boolean; text: string } | null>(null);
  const msg = note && note.ev === eventId ? note : null;

  useEffect(() => {
    if (!eventId) return;
    loadPrefs(eventId).then((p) => { setPrefs(p); setSaved(p); });
  }, [eventId]);

  const changed = JSON.stringify(prefs) !== JSON.stringify(saved);
  const finished = event?.state === 'finished';
  const ready = alertsAvailable();

  const save = async (next: AlertPrefs) => {
    if (!eventId) return;
    setBusy(true); setNote(null);
    try {
      await savePrefs(eventId, next, following);
      setPrefs(next); setSaved(next);
      setNote({ ev: eventId, ok: true, text: next.on ? 'Alerts are on for this event.' : 'Alerts are off for this event.' });
    } catch (e) {
      setNote({ ev: eventId, ok: false, text: friendlyError(e) });
    } finally {
      setBusy(false);
    }
  };

  if (!mem.isMember) {
    return (
      <View style={st.fill}>
        <TopBar title="Alerts" subtitle={event?.name} />
        <Locked title="Alerts are for fan members" text="A notification when a stage starts, when it's complete with the leaders, and when your favourite crew finishes."
          cta={mem.trialUsed ? 'See the fan packages' : `Start my ${mem.plans?.trial_days ?? 10}-day free trial`} onPress={() => router.push(mem.trialUsed ? '/plans' : '/welcome')} />
      </View>
    );
  }

  return (
    <View style={st.fill}>
      <TopBar title="Alerts" subtitle={event?.name} />
      <ScrollView contentContainerStyle={{ padding: 14, paddingBottom: 30 }}>
        <Card style={st.master}>
          <View style={st.iconBig}><Ionicons name="notifications" size={22} color="#fff" /></View>
          <View style={{ flex: 1 }}>
            <Text style={st.masterTitle}>Phone alerts</Text>
            <Text style={st.masterTxt}>{!ready ? 'Coming soon: phone alerts will arrive in an app update. Until then, open Results for live times.' : finished ? 'This event has finished. Alerts work for events that are still to run.' : 'Get a notification on this phone while the rally runs.'}</Text>
          </View>
          <Switch value={ready && prefs.on} disabled={busy || !ready} onValueChange={(v) => save({ ...prefs, on: v })}
            trackColor={{ true: C.red, false: '#CBD5E1' }} thumbColor="#fff" accessibilityLabel="Phone alerts" />
        </Card>

        <SectionTitle>Race updates</SectionTitle>
        <Card>
          <Option icon="flag-outline" title="Stage started, stage complete, loop complete, final results" text="With the leaders and their times. About 2 alerts per stage."
            on={prefs.race} onPress={() => setPrefs({ ...prefs, race: !prefs.race })} kind="check" />
          <Option icon="megaphone-outline" title="Official announcements" text="Stage cancelled or delayed, road closures, viewing point changes, podium about to start."
            on={prefs.news} onPress={() => setPrefs({ ...prefs, news: !prefs.news })} kind="check" line />
          <Option icon="ribbon-outline" title="A crew I follow takes the lead" text={following.length ? 'When one of your crews becomes rally leader.' : 'Follow crews with the star to use this.'}
            on={prefs.lead} onPress={() => setPrefs({ ...prefs, lead: !prefs.lead })} kind="check" line />
        </Card>

        <SectionTitle>Car times (starts and finishes)</SectionTitle>
        <Card style={{ paddingVertical: 4 }}>
          <Option icon="car-sport-outline" title="Every car, when it finishes a stage" on={prefs.cars === 'all'} onPress={() => setPrefs({ ...prefs, cars: 'all' })} />
          <Option icon="star-outline" title="Only the cars I follow" text={following.length ? `Following: ${following.map((c) => '#' + c).join(', ')}` : 'Tap the star next to a crew to follow it.'}
            on={prefs.cars === 'following'} onPress={() => setPrefs({ ...prefs, cars: 'following' })} line />
          <Option icon="remove-circle-outline" title="No car times" on={prefs.cars === 'none'} onPress={() => setPrefs({ ...prefs, cars: 'none' })} line />
        </Card>

        {changed && ready ? <View style={{ marginTop: 16 }}><Button title={busy ? 'Saving…' : prefs.on ? 'Save alert settings' : 'Save and turn alerts on'} icon="checkmark" disabled={busy} onPress={() => save({ ...prefs, on: true })} /></View> : null}
        {msg ? (
          <View style={[st.msg, { backgroundColor: msg.ok ? C.greenSoft : C.redSoft }]}>
            <Ionicons name={msg.ok ? 'checkmark-circle' : 'alert-circle'} size={18} color={msg.ok ? C.green : C.red} />
            <Text style={[st.msgTxt, { color: msg.ok ? '#14532D' : '#7F1D1D' }]}>{msg.text}</Text>
          </View>
        ) : null}

        <SectionTitle>Cars you follow</SectionTitle>
        <Card>
          {following.length ? (
            <View style={st.followWrap}>
              {following.map((c) => (
                <Pressable key={c} onPress={() => router.push({ pathname: '/crew/[car]', params: { car: c } })} onLongPress={() => toggleFollow(c)} style={st.followChip}>
                  <CarNo n={c} />
                  <Pressable onPress={() => toggleFollow(c)} hitSlop={10} accessibilityLabel={`Stop following car ${c}`}>
                    <Ionicons name="close" size={16} color={C.mute} />
                  </Pressable>
                </Pressable>
              ))}
            </View>
          ) : <Text style={st.muted}>{"You don't follow any car yet. Tap the star on the start list or a crew's page."}</Text>}
        </Card>
      </ScrollView>
    </View>
  );
}

function Option({ icon, title, text, on, onPress, line, kind = 'radio' }: {
  icon: keyof typeof Ionicons.glyphMap; title: string; text?: string; on: boolean; onPress: () => void; line?: boolean; kind?: 'radio' | 'check';
}) {
  const mark = kind === 'check' ? (on ? 'checkbox' : 'square-outline') : on ? 'radio-button-on' : 'radio-button-off';
  return (
    <Pressable onPress={onPress} accessibilityRole={kind === 'check' ? 'checkbox' : 'radio'} accessibilityState={{ checked: on }}
      style={[st.opt, line && { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line }]}>
      <Ionicons name={icon} size={20} color={C.mute} />
      <View style={{ flex: 1 }}>
        <Text style={st.optTitle}>{title}</Text>
        {text ? <Text style={st.optTxt}>{text}</Text> : null}
      </View>
      <Ionicons name={mark} size={22} color={on ? C.red : C.faint} />
    </Pressable>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  master: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  iconBig: { width: 42, height: 42, borderRadius: 12, backgroundColor: C.red, alignItems: 'center', justifyContent: 'center' },
  masterTitle: { fontSize: 16, fontFamily: F.black, color: C.ink },
  masterTxt: { fontFamily: F.regular, fontSize: 13, color: C.mute, marginTop: 2, lineHeight: 18 },
  opt: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12 },
  optTitle: { fontSize: 14.5, fontFamily: F.bold, color: C.ink },
  optTxt: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 2, lineHeight: 17 },
  msg: { flexDirection: 'row', alignItems: 'center', gap: 8, padding: 12, borderRadius: 12, marginTop: 12 },
  msgTxt: { flex: 1, fontFamily: F.semi, fontSize: 13 },
  followWrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  followChip: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: C.bg, borderRadius: 10, padding: 5, paddingRight: 9 },
  muted: { color: C.mute, fontFamily: F.regular, fontSize: 13.5, lineHeight: 19 },
});
