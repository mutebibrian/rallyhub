import type { ReactNode } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, View, type StyleProp, type ViewStyle } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import Ionicons from '@expo/vector-icons/Ionicons';
import { C } from './theme';
import { ago, flag } from '../lib/format';
import type { EventState } from '../lib/api';

/** Dark top bar with the screen title and the open event. */
export function TopBar({ title, subtitle, right }: { title: string; subtitle?: string; right?: ReactNode }) {
  const insets = useSafeAreaInsets();
  return (
    <View style={[s.top, { paddingTop: insets.top + 10 }]}>
      <View style={{ flex: 1 }}>
        <Text style={s.topTitle}>{title}</Text>
        {subtitle ? <Text style={s.topSub} numberOfLines={1}>{subtitle}</Text> : null}
      </View>
      {right}
    </View>
  );
}

export function Card({ children, style }: { children: ReactNode; style?: StyleProp<ViewStyle> }) {
  return <View style={[s.card, style]}>{children}</View>;
}

export function SectionTitle({ children, right }: { children: ReactNode; right?: ReactNode }) {
  return (
    <View style={s.secRow}>
      <Text style={s.sec}>{children}</Text>
      {right}
    </View>
  );
}

/** A row of choices that scrolls sideways (categories, stages…). */
export function Chips<T extends string | number>({ items, value, onChange, label }: {
  items: { key: T; label: string; sub?: string; disabled?: boolean }[];
  value: T;
  onChange: (k: T) => void;
  label?: string;
}) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={s.chips} accessibilityLabel={label}>
      {items.map((it) => {
        const on = it.key === value;
        return (
          <Pressable key={String(it.key)} disabled={it.disabled} onPress={() => onChange(it.key)}
            accessibilityRole="button" accessibilityState={{ selected: on, disabled: it.disabled }}
            style={[s.chip, on && s.chipOn, it.disabled && { opacity: 0.4 }]}>
            <Text style={[s.chipTxt, on && s.chipTxtOn]}>{it.label}</Text>
            {it.sub ? <Text style={[s.chipSub, on && { color: '#FECACA' }]}>{it.sub}</Text> : null}
          </Pressable>
        );
      })}
    </ScrollView>
  );
}

export function StateBadge({ state }: { state: EventState }) {
  const m = {
    live: ['LIVE', C.red, '#fff'],
    today: ['TODAY', C.red, '#fff'],
    upcoming: ['UPCOMING', C.amberSoft, C.amber],
    finished: ['FINISHED', C.greenSoft, C.green],
  }[state];
  return (
    <View style={[s.badge, { backgroundColor: m[1] }]}>
      {state === 'live' || state === 'today' ? <View style={s.dot} /> : null}
      <Text style={[s.badgeTxt, { color: m[2] }]}>{m[0]}</Text>
    </View>
  );
}

/** Car number plate. */
export function CarNo({ n, big }: { n: string; big?: boolean }) {
  return (
    <View style={[s.plate, big && { minWidth: 56, height: 40, borderRadius: 10 }]}>
      <Text style={[s.plateTxt, big && { fontSize: 20 }]}>{n}</Text>
    </View>
  );
}

/** Driver / co-driver lines with flags. */
export function Names({ driver, co, nat, sub }: { driver: string; co?: string; nat?: string; sub?: string }) {
  const f = flag(nat ?? '');
  return (
    <View style={{ flex: 1, minWidth: 0 }}>
      <Text style={s.driver} numberOfLines={1}>{f ? f + ' ' : ''}{driver || '—'}</Text>
      {co ? <Text style={s.co} numberOfLines={1}>{co}</Text> : null}
      {sub ? <Text style={s.sub} numberOfLines={1}>{sub}</Text> : null}
    </View>
  );
}

export function ClassTag({ cls, cls2 }: { cls: string; cls2?: string }) {
  if (!cls && !cls2) return null;
  return (
    <View style={{ flexDirection: 'row', gap: 4, marginTop: 4 }}>
      {cls ? <Text style={s.tag}>{cls}</Text> : null}
      {cls2 ? <Text style={[s.tag, { backgroundColor: '#EEF2FF', color: '#4338CA' }]}>{cls2}</Text> : null}
    </View>
  );
}

/** Shown when the data comes from the phone's copy (no connection). */
export function OfflineNote({ savedAt }: { savedAt: number }) {
  return (
    <View style={s.offline}>
      <Ionicons name="cloud-offline-outline" size={16} color={C.amber} />
      <Text style={s.offlineTxt}>No connection · showing results saved {ago(savedAt)}</Text>
    </View>
  );
}

export function Empty({ icon, title, text, action }: { icon: keyof typeof Ionicons.glyphMap; title: string; text?: string; action?: ReactNode }) {
  return (
    <View style={s.empty}>
      <View style={s.emptyIcon}><Ionicons name={icon} size={30} color={C.red} /></View>
      <Text style={s.emptyTitle}>{title}</Text>
      {text ? <Text style={s.emptyTxt}>{text}</Text> : null}
      {action}
    </View>
  );
}

export function Loading() {
  return <View style={s.empty}><ActivityIndicator color={C.red} size="large" /></View>;
}

export function Button({ title, icon, onPress, kind = 'red', disabled }: {
  title: string; icon?: keyof typeof Ionicons.glyphMap; onPress: () => void; kind?: 'red' | 'dark' | 'light'; disabled?: boolean;
}) {
  const bg = kind === 'red' ? C.red : kind === 'dark' ? C.dark : C.card;
  const fg = kind === 'light' ? C.ink : '#fff';
  return (
    <Pressable onPress={onPress} disabled={disabled} accessibilityRole="button"
      style={({ pressed }) => [s.btn, { backgroundColor: bg, opacity: disabled ? 0.5 : pressed ? 0.85 : 1 }, kind === 'light' && { borderWidth: 1, borderColor: C.line }]}>
      {icon ? <Ionicons name={icon} size={18} color={fg} /> : null}
      <Text style={[s.btnTxt, { color: fg }]}>{title}</Text>
    </Pressable>
  );
}

export const s = StyleSheet.create({
  top: { backgroundColor: C.dark, paddingHorizontal: 18, paddingBottom: 14, flexDirection: 'row', alignItems: 'flex-end', gap: 10 },
  topTitle: { color: '#fff', fontSize: 24, fontWeight: '800', letterSpacing: -0.3 },
  topSub: { color: '#9AA4B8', fontSize: 13, marginTop: 2, fontWeight: '600' },
  card: { backgroundColor: C.card, borderRadius: 16, padding: 14, borderWidth: StyleSheet.hairlineWidth, borderColor: C.line },
  secRow: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginTop: 22, marginBottom: 10 },
  sec: { fontSize: 13, fontWeight: '800', letterSpacing: 1.2, color: C.mute, textTransform: 'uppercase' },
  chips: { paddingHorizontal: 14, paddingVertical: 10, gap: 8 },
  chip: { paddingHorizontal: 14, paddingVertical: 8, borderRadius: 999, backgroundColor: C.card, borderWidth: 1, borderColor: C.line, alignItems: 'center' },
  chipOn: { backgroundColor: C.red, borderColor: C.red },
  chipTxt: { fontSize: 14, fontWeight: '700', color: C.ink },
  chipTxtOn: { color: '#fff' },
  chipSub: { fontSize: 10, color: C.mute, fontWeight: '600', marginTop: 1 },
  badge: { flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 9, paddingVertical: 4, borderRadius: 999, alignSelf: 'flex-start' },
  badgeTxt: { fontSize: 11, fontWeight: '800', letterSpacing: 1 },
  dot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#fff' },
  plate: { minWidth: 42, height: 32, borderRadius: 8, backgroundColor: C.dark, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 6 },
  plateTxt: { color: '#fff', fontWeight: '900', fontSize: 15, fontVariant: ['tabular-nums'] },
  driver: { fontSize: 15, fontWeight: '700', color: C.ink },
  co: { fontSize: 13, color: C.mute, marginTop: 1 },
  sub: { fontSize: 12, color: C.faint, marginTop: 2 },
  tag: { fontSize: 10, fontWeight: '800', color: C.red, backgroundColor: C.redSoft, paddingHorizontal: 6, paddingVertical: 2, borderRadius: 5, overflow: 'hidden' },
  offline: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: C.amberSoft, padding: 10, borderRadius: 12, marginHorizontal: 14, marginTop: 10 },
  offlineTxt: { color: '#92400E', fontSize: 13, fontWeight: '600', flex: 1 },
  empty: { alignItems: 'center', justifyContent: 'center', padding: 40, gap: 8 },
  emptyIcon: { width: 64, height: 64, borderRadius: 32, backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center', marginBottom: 6 },
  emptyTitle: { fontSize: 18, fontWeight: '800', color: C.ink, textAlign: 'center' },
  emptyTxt: { fontSize: 14, color: C.mute, textAlign: 'center', lineHeight: 20 },
  btn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingVertical: 13, paddingHorizontal: 18, borderRadius: 14 },
  btnTxt: { fontSize: 15, fontWeight: '800' },
});
