/** Events: every rally in the app; picking one opens it everywhere in the app. */
import { FlatList, Image, Pressable, RefreshControl, StyleSheet, Text, View } from 'react-native';
import { useState } from 'react';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { useStore } from '../../lib/store';
import type { EventCard } from '../../lib/api';
import { C, F } from '../../components/theme';
import { Empty, Loading, SectionTitle, StateBadge, TopBar } from '../../components/ui';

export default function EventsScreen() {
  const { events, eventsError, eventId, setEventId, refreshEvents } = useStore();
  const [refreshing, setRefreshing] = useState(false);
  const pull = async () => { setRefreshing(true); await refreshEvents(); setRefreshing(false); };
  const open = (e: EventCard) => { setEventId(e.id); router.navigate('/'); };
  const upcoming = events.filter((e) => e.state !== 'finished');
  const past = events.filter((e) => e.state === 'finished');
  const data: (EventCard | { header: string })[] = [
    ...(upcoming.length ? [{ header: 'Now and next' }, ...upcoming.slice().reverse()] : []),
    ...(past.length ? [{ header: 'Past events' }, ...past] : []),
  ];

  return (
    <View style={st.fill}>
      <TopBar title="Events" subtitle="Pick a rally to follow" />
      {!events.length ? (eventsError ? <Empty icon="cloud-offline-outline" title="No connection" text="Connect to the internet to load the events." /> : <Loading />) : (
        <FlatList
          data={data}
          keyExtractor={(x) => ('header' in x ? 'h-' + x.header : 'e-' + x.id)}
          contentContainerStyle={{ paddingHorizontal: 14, paddingBottom: 30 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={pull} colors={[C.red]} />}
          renderItem={({ item }) => {
            if ('header' in item) return <SectionTitle>{item.header}</SectionTitle>;
            const on = item.id === eventId;
            return (
              <Pressable onPress={() => open(item)} accessibilityRole="button" accessibilityState={{ selected: on }}
                style={({ pressed }) => [st.card, on && st.cardOn, pressed && { opacity: 0.85 }]}>
                {item.poster ? <Image source={{ uri: item.poster }} style={st.thumb} /> : (
                  <View style={[st.thumb, st.thumbEmpty]}><Ionicons name="flag" size={24} color={C.red} /></View>
                )}
                <View style={{ flex: 1, minWidth: 0 }}>
                  <StateBadge state={item.state} />
                  <Text style={st.name} numberOfLines={2}>{item.name}</Text>
                  <Text style={st.meta} numberOfLines={1}>{item.date_text}{item.venue ? ' · ' + item.venue : ''}</Text>
                </View>
                {on ? <Ionicons name="checkmark-circle" size={22} color={C.red} /> : <Ionicons name="chevron-forward" size={18} color={C.faint} />}
              </Pressable>
            );
          }}
        />
      )}
    </View>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  card: { flexDirection: 'row', alignItems: 'center', gap: 12, backgroundColor: C.card, borderRadius: 16, padding: 12, marginBottom: 10, borderWidth: 1, borderColor: C.line },
  cardOn: { borderColor: C.red, borderWidth: 2 },
  thumb: { width: 64, height: 78, borderRadius: 10, backgroundColor: C.line },
  thumbEmpty: { backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center' },
  name: { fontSize: 15, fontFamily: F.heavy, color: C.ink, marginTop: 6 },
  meta: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 3 },
});
