/** Start list: crews in start order, grouped by start time and lane; search and follow. */
import { useCallback, useMemo, useState } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, keys, type StartEntry } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useData } from '../../lib/useData';
import { C, F } from '../../components/theme';
import { CarNo, ClassTag, Empty, Loading, Locked, Names, OfflineNote, TopBar } from '../../components/ui';
import { useMember } from '../../lib/member';

type Group = { key: string; no: number; time: string | null; rows: StartEntry[] };

export default function StartListScreen() {
  const { eventId, event, isFollowing, toggleFollow } = useStore();
  const loader = useCallback(() => api.startList(eventId!), [eventId]);
  const m = useMember();
  const sl = useData(eventId && m.isMember ? keys.startList(eventId) : null, eventId && m.isMember ? loader : null);
  const [q, setQ] = useState('');

  const groups = useMemo<Group[]>(() => {
    const term = q.trim().toLowerCase();
    const list = (sl.data?.entries ?? []).filter((e) => !term || [e.car, e.driver, e.co_driver, e.vehicle, e.team].some((v) => (v || '').toLowerCase().includes(term)));
    const out: Group[] = [];
    for (const e of list) {
      const last = out[out.length - 1];
      if (last && last.no === e.group) last.rows.push(e);
      else out.push({ key: 'g' + e.group + '-' + e.order, no: e.group, time: e.time, rows: [e] });
    }
    return out;
  }, [sl.data, q]);

  const total = sl.data?.entries.length ?? 0;

  if (!m.isMember) {
    return (
      <View style={st.fill}>
        <TopBar title="Start list" subtitle={event?.name} />
        <Locked title="The start list is for fan members" text="Every crew, car number, lane and start time, with search and the crews you follow."
          cta={m.trialUsed ? 'See the fan packages' : `Start my ${m.plans?.trial_days ?? 10}-day free trial`} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />
      </View>
    );
  }

  return (
    <View style={st.fill}>
      <TopBar title="Start list" subtitle={event?.name} />
      {sl.cached ? <OfflineNote savedAt={sl.savedAt} /> : null}
      {!sl.data ? (sl.error ? <Empty icon="cloud-offline-outline" title="Can't load the start list" text="Check your connection and try again." /> : <Loading />) :
        !sl.data.published ? (
          <Empty icon="time-outline" title="Start list not out yet" text="The start list shows here as soon as the organisers publish it." />
        ) : (
          <FlatList
            data={groups}
            keyExtractor={(g) => g.key}
            contentContainerStyle={{ padding: 14, paddingBottom: 30 }}
            refreshControl={<RefreshControl refreshing={sl.refreshing} onRefresh={sl.refresh} colors={[C.red]} />}
            ListHeaderComponent={
              <View>
                <View style={st.search}>
                  <Ionicons name="search" size={18} color={C.faint} />
                  <TextInput value={q} onChangeText={setQ} placeholder="Search car, driver or co-driver" placeholderTextColor={C.faint}
                    style={st.input} returnKeyType="search" autoCorrect={false} clearButtonMode="while-editing" accessibilityLabel="Search the start list" />
                </View>
                <Text style={st.count}>{total} crews{sl.data.first_start ? ` · first car ${sl.data.first_start}` : ''}</Text>
              </View>
            }
            ListEmptyComponent={<Empty icon="search" title="No crew found" text={`Nothing matches "${q}".`} />}
            renderItem={({ item: g }) => (
              <View style={st.group}>
                <View style={st.groupHead}>
                  <Text style={st.groupNo}>START {g.no}</Text>
                  {g.time ? <Text style={st.groupTime}>{g.time}</Text> : null}
                </View>
                {g.rows.map((e, i) => (
                  <Pressable key={e.order} onPress={() => router.push({ pathname: '/crew/[car]', params: { car: e.car } })}
                    style={({ pressed }) => [st.row, i > 0 && st.line, pressed && { backgroundColor: C.bg }]}>
                    {e.lane ? <Text style={[st.lane, e.lane === 'B' && { backgroundColor: C.red }]}>LANE {e.lane}</Text> : null}
                    <CarNo n={e.car} />
                    <View style={{ flex: 1 }}>
                      <Names driver={e.driver} co={e.co_driver} sub={[e.vehicle, e.team].filter(Boolean).join(' · ')} />
                      <ClassTag cls={e.class} cls2={e.division} />
                    </View>
                    <Pressable onPress={() => toggleFollow(e.car)} hitSlop={12} accessibilityRole="button"
                      accessibilityLabel={isFollowing(e.car) ? `Stop following car ${e.car}` : `Follow car ${e.car}`}>
                      <Ionicons name={isFollowing(e.car) ? 'star' : 'star-outline'} size={22} color={isFollowing(e.car) ? C.gold : C.faint} />
                    </Pressable>
                  </Pressable>
                ))}
              </View>
            )}
          />
        )}
    </View>
  );
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  search: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: C.card, borderRadius: 14, paddingHorizontal: 12, borderWidth: 1, borderColor: C.line },
  input: { flex: 1, paddingVertical: 11, fontFamily: F.regular, fontSize: 15, color: C.ink },
  count: { color: C.mute, fontFamily: F.bold, fontSize: 13, marginVertical: 12 },
  group: { backgroundColor: C.card, borderRadius: 16, marginBottom: 12, overflow: 'hidden', borderWidth: StyleSheet.hairlineWidth, borderColor: C.line },
  groupHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', backgroundColor: '#F7F8FA', paddingHorizontal: 14, paddingVertical: 9 },
  groupNo: { fontFamily: F.heavy, letterSpacing: 1.2, color: C.mute, fontSize: 12 },
  groupTime: { fontFamily: F.black, color: C.red, fontSize: 16, fontVariant: ['tabular-nums'] },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, paddingVertical: 12 },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  lane: { fontSize: 9, fontFamily: F.black, color: '#fff', backgroundColor: C.ink, paddingHorizontal: 5, paddingVertical: 3, borderRadius: 5, overflow: 'hidden', letterSpacing: 0.5 },
});
