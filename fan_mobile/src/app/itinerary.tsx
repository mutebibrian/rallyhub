/** Itinerary: every part of the rally day with its live status (upcoming, ongoing, completed, delayed, cancelled). */
import { Linking, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../lib/store';
import { C, F, shadow } from '../components/theme';
import { Empty, Loading, OfflineNote, SectionTitle } from '../components/ui';
import { dayLabel, hm, StatusPill, useHub } from '../components/hub';
import type { ItinItem } from '../lib/api';

const ICON: Record<string, keyof typeof Ionicons.glyphMap> = {
  ceremonial: 'flag', scrutineering: 'construct', admin: 'document-text', shakedown: 'car-sport', stage: 'speedometer', power: 'flash',
  service: 'build', regroup: 'pause-circle', tc: 'time', podium: 'trophy', briefing: 'megaphone', other: 'ellipse',
};

export default function Itinerary() {
  const { eventId, event } = useStore();
  const live = event?.state === 'live' || event?.state === 'today';
  const d = useHub(eventId, live ? 30000 : 0);
  if (!d.data) return d.error ? <Empty icon="cloud-offline-outline" title="Couldn't load the itinerary" /> : <Loading />;
  const items = d.data.itinerary;
  const days: { day: string; items: ItinItem[] }[] = [];
  for (const it of items) {
    const k = dayLabel(it.new_time ?? it.starts);
    if (!days.length || days[days.length - 1].day !== k) days.push({ day: k, items: [] });
    days[days.length - 1].items.push(it);
  }
  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingTop: 0, paddingBottom: 40 }}
      refreshControl={<RefreshControl refreshing={d.refreshing} onRefresh={d.refresh} colors={[C.red]} />}>
      {d.cached ? <View style={{ marginHorizontal: -14 }}><OfflineNote savedAt={d.savedAt} /></View> : null}
      {!items.length ? <Empty icon="calendar-outline" title="No itinerary yet" text="The organisers publish the times of every stage, service and ceremony here." /> : null}
      {days.map((g) => (
        <View key={g.day}>
          <SectionTitle>{g.day}</SectionTitle>
          {g.items.map((it) => {
            const off = it.status === 'cancelled' || it.status === 'completed';
            return (
              <View key={it.id} style={[st.item, it.status === 'ongoing' && st.now, off && { opacity: 0.7 }]}>
                <View style={st.time}>
                  <Text style={[st.hm, it.status === 'cancelled' && st.strike]}>{hm(it.new_time ?? it.starts)}</Text>
                  {it.new_time ? <Text style={st.was}>{hm(it.starts)}</Text> : null}
                  {it.ends ? <Text style={st.was}>to {hm(it.ends)}</Text> : null}
                </View>
                <View style={[st.icon, it.kind === 'stage' || it.kind === 'power' ? { backgroundColor: C.red } : null]}>
                  <Ionicons name={ICON[it.kind] ?? 'ellipse'} size={15} color={it.kind === 'stage' || it.kind === 'power' ? '#fff' : C.ink2} />
                </View>
                <View style={{ flex: 1 }}>
                  <Text style={[st.title, it.status === 'cancelled' && st.strike]}>{it.title}</Text>
                  <Text style={st.kind}>{[it.kind_label.toLowerCase() !== it.title.toLowerCase() ? it.kind_label : '', it.location].filter(Boolean).join(' · ')}</Text>
                  {it.note ? <Text style={st.note}>{it.note}</Text> : null}
                  <View style={{ flexDirection: 'row', gap: 10, alignItems: 'center', marginTop: 6 }}>
                    <StatusPill status={it.status} label={it.status_label} />
                    {it.lat != null && it.lng != null ? (
                      <Text style={st.dir} onPress={() => Linking.openURL(`https://www.google.com/maps/dir/?api=1&destination=${it.lat},${it.lng}`)}>Directions</Text>
                    ) : null}
                  </View>
                </View>
              </View>
            );
          })}
        </View>
      ))}
      {items.length ? <Text style={st.foot}>Times are rally time (East Africa). Delays and cancellations show here as soon as rally control announces them.</Text> : null}
    </ScrollView>
  );
}

const st = StyleSheet.create({
  item: { flexDirection: 'row', gap: 12, backgroundColor: C.card, borderRadius: 16, padding: 12, marginBottom: 8, ...shadow },
  now: { borderWidth: 2, borderColor: C.green },
  time: { width: 50, alignItems: 'flex-start' },
  hm: { fontFamily: F.black, fontSize: 16, color: C.ink, fontVariant: ['tabular-nums'] },
  was: { fontFamily: F.semi, fontSize: 11.5, color: C.faint, textDecorationLine: 'none' },
  strike: { textDecorationLine: 'line-through', color: C.mute },
  icon: { width: 30, height: 30, borderRadius: 9, backgroundColor: C.bg, alignItems: 'center', justifyContent: 'center' },
  title: { fontFamily: F.heavy, fontSize: 15, color: C.ink },
  kind: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 1 },
  note: { fontFamily: F.regular, fontSize: 12.5, color: C.ink2, marginTop: 4 },
  dir: { fontFamily: F.bold, fontSize: 12.5, color: C.blue },
  foot: { fontFamily: F.regular, fontSize: 12, color: C.faint, marginTop: 14, textAlign: 'center' },
});
