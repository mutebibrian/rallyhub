import { useState, type ReactNode } from 'react';
import { ActivityIndicator, Image, Pressable, ScrollView, StyleSheet, Text, View, type ImageStyle, type StyleProp, type ViewStyle } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { LinearGradient } from 'expo-linear-gradient';
import Ionicons from '@expo/vector-icons/Ionicons';
import { C, F, shadow } from './theme';
import { ago, flag } from '../lib/format';
import type { EventState } from '../lib/api';
import { useSettings } from '../lib/settings';

/** Light top bar: logo, screen title and the open event, with a red line under it. */
export function TopBar({ title, subtitle, right }: { title: string; subtitle?: string; right?: ReactNode }) {
  const insets = useSafeAreaInsets();
  return (
    <View style={[s.top, { paddingTop: insets.top + 10 }]}>
      <Image source={require('../../assets/icon.png')} style={s.topLogo} />
      <View style={{ flex: 1, minWidth: 0 }}>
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
      <View style={s.secBar} />
      <Text style={s.sec}>{children}</Text>
      <View style={{ flex: 1 }} />
      {right}
    </View>
  );
}

/** A row of choices that scrolls sideways (categories, stages…). */
export function Chips<T extends string | number>({ items, value, onChange, label, small }: {
  items: { key: T; label: string; sub?: string; disabled?: boolean }[];
  value: T;
  onChange: (k: T) => void;
  label?: string;
  small?: boolean;
}) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ flexGrow: 0, flexShrink: 0 }} contentContainerStyle={s.chips} accessibilityLabel={label}>
      {items.map((it) => {
        const on = it.key === value;
        return (
          <Pressable key={String(it.key)} disabled={it.disabled} onPress={() => onChange(it.key)}
            accessibilityRole="button" accessibilityState={{ selected: on, disabled: it.disabled }}
            style={[s.chip, small && s.chipSmall, on && s.chipOn, it.disabled && { opacity: 0.4 }]}>
            <Text style={[s.chipTxt, small && { fontSize: 13 }, on && s.chipTxtOn]}>{it.label}</Text>
            {it.sub ? <Text style={[s.chipSub, on && { color: '#FFD9D6' }]}>{it.sub}</Text> : null}
          </Pressable>
        );
      })}
    </ScrollView>
  );
}

export function StateBadge({ state, onDark }: { state: EventState; onDark?: boolean }) {
  const m = {
    live: ['LIVE NOW', C.red, '#fff'],
    today: ['TODAY', C.red, '#fff'],
    upcoming: ['UPCOMING', onDark ? 'rgba(255,255,255,0.18)' : C.amberSoft, onDark ? '#fff' : C.amber],
    finished: ['FINISHED', onDark ? 'rgba(255,255,255,0.2)' : C.greenSoft, onDark ? '#fff' : C.green],
  }[state];
  return (
    <View style={[s.badge, { backgroundColor: m[1] }]}>
      {state === 'live' || state === 'today' ? <View style={s.dot} /> : state === 'finished' ? <Ionicons name="checkmark-circle" size={12} color={m[2]} /> : null}
      <Text style={[s.badgeTxt, { color: m[2] }]}>{m[0]}</Text>
    </View>
  );
}

/** Car number plate: white with a red edge, like a rally door number. */
export function CarNo({ n, big }: { n: string; big?: boolean }) {
  return (
    <View style={[s.plate, big && s.plateBig]}>
      <Text style={[s.plateTxt, big && { fontSize: 22 }]}>{n}</Text>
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
    <View style={{ flexDirection: 'row', gap: 4, marginTop: 5 }}>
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
      <Text style={s.offlineTxt}>No connection · last updated {new Date(savedAt).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })} ({ago(savedAt)})</Text>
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

export function Button({ title, icon, onPress, kind = 'red', disabled, style }: {
  title: string; icon?: keyof typeof Ionicons.glyphMap; onPress: () => void; kind?: 'red' | 'light' | 'ghost'; disabled?: boolean; style?: StyleProp<ViewStyle>;
}) {
  const fg = kind === 'red' ? '#fff' : kind === 'ghost' ? C.red : C.ink;
  const inner = (
    <>
      {icon ? <Ionicons name={icon} size={18} color={fg} /> : null}
      <Text style={[s.btnTxt, { color: fg }]}>{title}</Text>
    </>
  );
  return (
    <Pressable onPress={onPress} disabled={disabled} accessibilityRole="button"
      style={({ pressed }) => [{ opacity: disabled ? 0.5 : pressed ? 0.85 : 1, borderRadius: 14 }, style]}>
      {kind === 'red' ? (
        <LinearGradient colors={[C.red, C.red2]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={[s.btn, s.btnShadow]}>{inner}</LinearGradient>
      ) : (
        <View style={[s.btn, kind === 'light' ? { backgroundColor: C.card, borderWidth: 1, borderColor: C.line } : { backgroundColor: C.redSoft }]}>{inner}</View>
      )}
    </Pressable>
  );
}

/** In place of a members-only part: what it is, and a button to the free trial / packages. */
export function Locked({ title, text, cta, onPress }: { title: string; text: string; cta: string; onPress: () => void }) {
  return (
    <View style={s.lock}>
      <LinearGradient colors={['#FFF1F0', '#FFFFFF']} style={s.lockCard}>
        <View style={s.lockIcon}><Ionicons name="lock-closed" size={24} color="#fff" /></View>
        <Text style={s.lockTitle}>{title}</Text>
        <Text style={s.lockTxt}>{text}</Text>
        <Button title={cta} icon="sparkles" onPress={onPress} style={{ alignSelf: 'stretch', marginTop: 6 }} />
      </LinearGradient>
    </View>
  );
}

export const s = StyleSheet.create({
  top: { backgroundColor: C.card, paddingHorizontal: 16, paddingBottom: 12, flexDirection: 'row', alignItems: 'center', gap: 12, borderBottomWidth: 3, borderBottomColor: C.red },
  topLogo: { width: 36, height: 36, borderRadius: 10 },
  topTitle: { color: C.ink, fontSize: 22, fontFamily: F.heavy, letterSpacing: -0.4 },
  topSub: { color: C.mute, fontSize: 12.5, marginTop: 1, fontFamily: F.semi },
  card: { backgroundColor: C.card, borderRadius: 18, padding: 14, ...shadow },
  secRow: { flexDirection: 'row', alignItems: 'center', gap: 8, marginTop: 24, marginBottom: 10 },
  secBar: { width: 4, height: 16, borderRadius: 2, backgroundColor: C.red },
  sec: { fontSize: 15, fontFamily: F.heavy, color: C.ink, letterSpacing: -0.2 },
  chips: { paddingHorizontal: 14, paddingVertical: 8, gap: 8 },
  chip: { paddingHorizontal: 16, paddingVertical: 9, borderRadius: 999, backgroundColor: C.card, borderWidth: 1, borderColor: C.line, alignItems: 'center' },
  chipSmall: { paddingHorizontal: 13, paddingVertical: 7 },
  chipOn: { backgroundColor: C.red, borderColor: C.red },
  chipTxt: { fontSize: 14, fontFamily: F.bold, color: C.ink2 },
  chipTxtOn: { color: '#fff' },
  chipSub: { fontSize: 10, color: C.mute, fontFamily: F.semi, marginTop: 1 },
  badge: { flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 10, paddingVertical: 4, borderRadius: 999, alignSelf: 'flex-start' },
  badgeTxt: { fontSize: 11, fontFamily: F.heavy, letterSpacing: 1 },
  dot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#fff' },
  plate: { minWidth: 44, height: 34, borderRadius: 9, backgroundColor: '#fff', borderWidth: 2, borderColor: C.red, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 6 },
  plateBig: { minWidth: 62, height: 46, borderRadius: 12, borderWidth: 3 },
  plateTxt: { color: C.ink, fontFamily: F.black, fontSize: 16, fontVariant: ['tabular-nums'] },
  driver: { fontSize: 15, fontFamily: F.bold, color: C.ink },
  co: { fontSize: 13, fontFamily: F.regular, color: C.mute, marginTop: 1 },
  sub: { fontSize: 12, fontFamily: F.regular, color: C.faint, marginTop: 2 },
  tag: { fontSize: 10, fontFamily: F.heavy, color: C.red, backgroundColor: C.redSoft, paddingHorizontal: 6, paddingVertical: 2, borderRadius: 5, overflow: 'hidden' },
  offline: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: C.amberSoft, padding: 10, borderRadius: 12, marginHorizontal: 14, marginTop: 10 },
  offlineTxt: { color: '#92400E', fontSize: 13, fontFamily: F.semi, flex: 1 },
  empty: { alignItems: 'center', justifyContent: 'center', padding: 40, gap: 8 },
  emptyIcon: { width: 64, height: 64, borderRadius: 32, backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center', marginBottom: 6 },
  emptyTitle: { fontSize: 18, fontFamily: F.heavy, color: C.ink, textAlign: 'center' },
  emptyTxt: { fontSize: 14, fontFamily: F.regular, color: C.mute, textAlign: 'center', lineHeight: 20 },
  btn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingVertical: 14, paddingHorizontal: 18, borderRadius: 14 },
  btnShadow: { shadowColor: C.red, shadowOpacity: 0.35, shadowRadius: 10, shadowOffset: { width: 0, height: 6 }, elevation: 4 },
  btnTxt: { fontSize: 15.5, fontFamily: F.heavy },
  lock: { padding: 16 },
  lockCard: { borderRadius: 22, padding: 22, alignItems: 'center', gap: 8, borderWidth: 1, borderColor: '#FBD5D2' },
  lockIcon: { width: 56, height: 56, borderRadius: 28, backgroundColor: C.red, alignItems: 'center', justifyContent: 'center', marginBottom: 4 },
  lockTitle: { fontSize: 19, fontFamily: F.heavy, color: C.ink, textAlign: 'center' },
  lockTxt: { fontSize: 14, fontFamily: F.regular, color: C.mute, textAlign: 'center', lineHeight: 20 },
});

/**
 * A photo from the internet. In low-data mode it waits for a tap ("Tap to load photo"), so a fan on
 * weak or costly data only downloads the pictures they want.
 */
export function NetImage({ uri, style, label, resizeMode = 'cover' }: {
  uri: string; style: StyleProp<ImageStyle>; label?: string; resizeMode?: 'cover' | 'contain';
}) {
  const { lowData } = useSettings();
  const [asked, setAsked] = useState(false);
  if (lowData && !asked) {
    return (
      <Pressable onPress={() => setAsked(true)} style={[style, ui.imgWait]} accessibilityRole="button" accessibilityLabel={'Load photo' + (label ? ': ' + label : '')}>
        <Ionicons name="image-outline" size={22} color={C.faint} />
        <Text style={ui.imgWaitTxt}>Tap to load photo</Text>
      </Pressable>
    );
  }
  return <Image source={{ uri }} style={style} resizeMode={resizeMode} accessibilityLabel={label} />;
}

export type ResultStatus = 'live' | 'provisional' | 'official' | 'amended' | 'upcoming';
const STATUS_LOOK: Record<ResultStatus, { bg: string; fg: string; icon: keyof typeof Ionicons.glyphMap }> = {
  live: { bg: C.redSoft, fg: C.red, icon: 'radio-button-on' },
  provisional: { bg: C.amberSoft, fg: '#92400E', icon: 'time-outline' },
  official: { bg: C.greenSoft, fg: C.green, icon: 'checkmark-circle' },
  amended: { bg: '#EEF0FF', fg: C.violet, icon: 'create-outline' },
  upcoming: { bg: C.line, fg: C.mute, icon: 'calendar-outline' },
};

/** Live / Provisional / Official / Amended, as the server reports it. */
export function StatusPill({ status, label }: { status: ResultStatus; label: string }) {
  const l = STATUS_LOOK[status] ?? STATUS_LOOK.provisional;
  return (
    <View style={[ui.pill, { backgroundColor: l.bg }]} accessibilityLabel={'Results status: ' + label}>
      <Ionicons name={l.icon} size={12} color={l.fg} />
      <Text style={[ui.pillTxt, { color: l.fg }]}>{label.toUpperCase()}</Text>
    </View>
  );
}

const ui = StyleSheet.create({
  imgWait: { backgroundColor: C.line, alignItems: 'center', justifyContent: 'center', gap: 4 },
  imgWaitTxt: { fontFamily: F.semi, fontSize: 11.5, color: C.mute },
  pill: { flexDirection: 'row', alignItems: 'center', gap: 4, alignSelf: 'flex-start', paddingHorizontal: 8, paddingVertical: 3, borderRadius: 999 },
  pillTxt: { fontFamily: F.bold, fontSize: 10.5, letterSpacing: 0.4 },
});
