/** Pieces shared by the fan hub screens: times, status pills, the live crew card and the shareable driver card. */
import { useCallback, type ComponentRef, type ReactNode, type Ref } from 'react';
import { Image, Pressable, StyleSheet, Text, View } from 'react-native';
import { router } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { LinearGradient } from 'expo-linear-gradient';
import { hub, hubKeys, type CrewLive, type ItinStatus } from '../lib/api';
import { useData } from '../lib/useData';
import { fmtGap, fmtPen, fmtTime, flag } from '../lib/format';
import { C, F, podium, shadow } from './theme';
import { CarNo } from './ui';

/** The event's hub data (posts, itinerary, guide, safety, photos), refreshed while the screen is open. */
export function useHub(eventId: number | null, every = 0) {
  const loader = useCallback(() => hub.hub(eventId as number), [eventId]);
  return useData(eventId ? hubKeys.hub(eventId) : null, eventId ? loader : null, every);
}

/** "14:05" from a server time (always rally time, whatever the phone's time zone). */
export function hm(iso: string | null | undefined): string {
  const m = /T(\d{2}):(\d{2})/.exec(iso ?? '') ?? /\s(\d{2}):(\d{2})/.exec(iso ?? '');
  return m ? `${m[1]}:${m[2]}` : '';
}
/** "Sat 26 Dec" from a server time. */
export function dayLabel(iso: string): string {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso);
  if (!m) return '';
  const d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
  return d.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' });
}
/** "5 min ago", "14:05", "Sat 14:05" for feed items. */
export function when(iso: string, now = Date.now()): string {
  const t = Date.parse(iso);
  if (!isFinite(t)) return '';
  const m = Math.round((now - t) / 60000);
  if (m < 1) return 'now';
  if (m < 60) return `${m} min ago`;
  if (m < 60 * 20) return hm(iso);
  return `${dayLabel(iso).split(' ')[0]} ${hm(iso)}`;
}

const ITIN_COLORS: Record<ItinStatus, [string, string]> = {
  scheduled: [C.blueSoft, C.blue], ongoing: [C.greenSoft, C.green], completed: ['#EEF0F4', C.mute],
  delayed: [C.amberSoft, C.amber], cancelled: [C.redSoft, C.red],
};
export function StatusPill({ status, label }: { status: ItinStatus; label: string }) {
  const [bg, fg] = ITIN_COLORS[status] ?? ITIN_COLORS.scheduled;
  return (
    <View style={[h.pill, { backgroundColor: bg }]}>
      {status === 'ongoing' ? <View style={[h.dot, { backgroundColor: fg }]} /> : null}
      <Text style={[h.pillTxt, { color: fg }]}>{label.toUpperCase()}</Text>
    </View>
  );
}

export function Pill({ text, color = C.red, bg = C.redSoft, icon }: { text: string; color?: string; bg?: string; icon?: keyof typeof Ionicons.glyphMap }) {
  return (
    <View style={[h.pill, { backgroundColor: bg }]}>
      {icon ? <Ionicons name={icon} size={11} color={color} /> : null}
      <Text style={[h.pillTxt, { color }]}>{text}</Text>
    </View>
  );
}

/** A label and a value on one line, with an icon. */
export function InfoRow({ icon, title, children, onPress, line }: { icon: keyof typeof Ionicons.glyphMap; title: string; children?: ReactNode; onPress?: () => void; line?: boolean }) {
  const body = (
    <View style={[h.info, line && h.line]}>
      <View style={h.infoIcon}><Ionicons name={icon} size={17} color={C.red} /></View>
      <View style={{ flex: 1 }}>
        <Text style={h.infoTitle}>{title}</Text>
        {typeof children === 'string' ? <Text style={h.infoTxt}>{children}</Text> : children}
      </View>
      {onPress ? <Ionicons name="chevron-forward" size={18} color={C.faint} /> : null}
    </View>
  );
  return onPress ? <Pressable onPress={onPress} accessibilityRole="button">{body}</Pressable> : body;
}

const STATE: Record<CrewLive['state'], { text: string; color: string; bg: string; icon: keyof typeof Ionicons.glyphMap }> = {
  not_started: { text: 'Not started', color: C.mute, bg: '#EEF0F4', icon: 'time-outline' },
  on_stage: { text: 'On stage', color: C.green, bg: C.greenSoft, icon: 'speedometer' },
  between: { text: 'Between stages', color: C.blue, bg: C.blueSoft, icon: 'swap-horizontal' },
  finished: { text: 'Finished', color: C.ink, bg: '#EEF0F4', icon: 'flag' },
  retired: { text: 'Retired', color: C.red, bg: C.redSoft, icon: 'close-circle' },
};

/** Follow My Driver: where a crew is right now, their last stage, what's next and their championship place. */
export function CrewLiveCard({ c, compact, noHead }: { c: CrewLive; compact?: boolean; noHead?: boolean }) {
  const s = STATE[c.state] ?? STATE.not_started;
  const place = c.state === 'retired' ? c.out_status || 'OUT' : c.pos ? `P${c.pos}` : '–';
  return (
    <Pressable onPress={() => router.push({ pathname: '/crew/[car]', params: { car: c.car } })} style={h.crew} accessibilityRole="button">
      {noHead ? <Text style={h.nowLbl}>RIGHT NOW</Text> : null}
      {noHead ? null : <View style={h.crewTop}>
        <CarNo n={c.car} />
        <View style={{ flex: 1, minWidth: 0 }}>
          <Text style={h.crewName} numberOfLines={1}>{flag(c.nat) ? flag(c.nat) + ' ' : ''}{c.driver}</Text>
          <Text style={h.crewSub} numberOfLines={1}>{c.co_driver || c.vehicle}</Text>
        </View>
        <View style={{ alignItems: 'flex-end' }}>
          <Text style={[h.place, { color: podium(c.pos) ?? (c.state === 'retired' ? C.red : C.ink) }]}>{place}</Text>
          <Text style={h.gap}>{c.state === 'retired' ? '' : c.pos === 1 ? 'Leader' : c.gap ? fmtGap(c.gap) : ''}</Text>
        </View>
      </View>}
      <View style={h.crewPills}>
        <Pill text={c.state === 'on_stage' && c.on_stage ? `On ${c.on_stage.code} since ${hm(c.on_stage.since)}` : s.text} color={s.color} bg={s.bg} icon={s.icon} />
        {c.champ ? <Pill text={`${c.champ.table} P${c.champ.pos} · ${c.champ.points} pts`} color={C.violet} bg="#EEF0FF" icon="trophy" /> : null}
        {c.penalty ? <Pill text={`Penalty ${fmtPen(c.penalty)}`} color={C.amber} bg={C.amberSoft} icon="alert-circle" /> : null}
      </View>
      {!compact ? (
        <View style={h.crewGrid}>
          <View style={h.cell}>
            <Text style={h.cellLbl}>LAST STAGE</Text>
            <Text style={h.cellVal}>{c.last ? `${c.last.code} ${c.last.time ? fmtTime(c.last.time) : ''}` : '–'}</Text>
            {c.last?.pos ? <Text style={h.cellSub}>{`P${c.last.pos} on the stage`}</Text> : null}
          </View>
          <View style={[h.cell, { borderLeftWidth: StyleSheet.hairlineWidth, borderLeftColor: C.line }]}>
            <Text style={h.cellLbl}>NEXT</Text>
            <Text style={h.cellVal} numberOfLines={1}>{c.state === 'retired' || c.state === 'finished' ? '–' : c.next ? c.next.code : '–'}</Text>
            {c.next?.at && c.state !== 'retired' && c.state !== 'finished' ? <Text style={h.cellSub}>{`Starts ${hm(c.next.at)}`}</Text> : null}
          </View>
        </View>
      ) : null}
      {!compact && c.penalties.length ? <Text style={h.pen} numberOfLines={2}>{c.penalties[c.penalties.length - 1]}</Text> : null}
    </Pressable>
  );
}

/** The picture a fan shares: car number, crew, position and the event — rendered off-screen and captured. */
export type ShareRef = ComponentRef<typeof View>;
export function DriverShareCard({ car, driver, co, vehicle, place, line, event, ref }: {
  car: string; driver: string; co: string; vehicle: string; place: string; line: string; event: string; ref?: Ref<ShareRef>;
}) {
    return (
      <View ref={ref} collapsable={false} style={h.share}>
        <LinearGradient colors={['#1A0000', '#7A0300', '#E10600']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={h.shareBg}>
          <View style={h.shareHead}>
            <Image source={require('../../assets/icon.png')} style={h.shareLogo} />
            <Text style={h.shareBrand}>RALLY HUB</Text>
            <View style={{ flex: 1 }} />
            <Text style={h.shareFan}>I’M SUPPORTING</Text>
          </View>
          <View style={h.sharePlate}><Text style={h.sharePlateTxt}>{car}</Text></View>
          <Text style={h.shareDriver}>{driver}</Text>
          {co ? <Text style={h.shareCo}>{co}</Text> : null}
          {vehicle ? <Text style={h.shareCar}>{vehicle}</Text> : null}
          {place ? (
            <View style={h.sharePlaceRow}>
              <Text style={h.sharePlace}>{place}</Text>
              {line ? <Text style={h.shareLine}>{line}</Text> : null}
            </View>
          ) : null}
          <Text style={h.shareEvent}>{event}</Text>
          <Text style={h.shareUrl}>Live results · rally-hub.app/app</Text>
        </LinearGradient>
      </View>
    );
}

const h = StyleSheet.create({
  pill: { flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 9, paddingVertical: 4, borderRadius: 999, alignSelf: 'flex-start' },
  pillTxt: { fontSize: 11, fontFamily: F.heavy, letterSpacing: 0.3 },
  dot: { width: 7, height: 7, borderRadius: 4 },
  info: { flexDirection: 'row', gap: 12, paddingVertical: 12, alignItems: 'flex-start' },
  line: { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: C.line },
  infoIcon: { width: 32, height: 32, borderRadius: 10, backgroundColor: C.redSoft, alignItems: 'center', justifyContent: 'center' },
  infoTitle: { fontFamily: F.bold, fontSize: 14, color: C.ink },
  infoTxt: { fontFamily: F.regular, fontSize: 13.5, color: C.ink2, marginTop: 2, lineHeight: 19 },
  crew: { backgroundColor: C.card, borderRadius: 18, padding: 14, ...shadow },
  crewTop: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  crewName: { fontFamily: F.heavy, fontSize: 15.5, color: C.ink },
  crewSub: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, marginTop: 1 },
  place: { fontFamily: F.black, fontSize: 20, fontVariant: ['tabular-nums'] },
  gap: { fontFamily: F.semi, fontSize: 12, color: C.mute, fontVariant: ['tabular-nums'] },
  crewPills: { flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginTop: 10 },
  nowLbl: { fontFamily: F.heavy, fontSize: 10.5, color: C.faint, letterSpacing: 1 },
  crewGrid: { flexDirection: 'row', marginTop: 12, backgroundColor: C.bg, borderRadius: 12 },
  cell: { flex: 1, padding: 10 },
  cellLbl: { fontFamily: F.heavy, fontSize: 10, color: C.faint, letterSpacing: 1 },
  cellVal: { fontFamily: F.heavy, fontSize: 15, color: C.ink, marginTop: 3, fontVariant: ['tabular-nums'] },
  cellSub: { fontFamily: F.regular, fontSize: 12, color: C.mute, marginTop: 1 },
  pen: { fontFamily: F.semi, fontSize: 12, color: C.amber, marginTop: 8 },
  share: { width: 360, height: 450, position: 'absolute', left: -10000, top: 0 },
  shareBg: { flex: 1, padding: 24 },
  shareHead: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  shareLogo: { width: 30, height: 30, borderRadius: 8 },
  shareBrand: { color: '#fff', fontFamily: F.black, fontSize: 15, letterSpacing: 2 },
  shareFan: { color: '#FFD9D6', fontFamily: F.heavy, fontSize: 10, letterSpacing: 1.5 },
  sharePlate: { marginTop: 34, alignSelf: 'flex-start', backgroundColor: '#fff', borderRadius: 14, paddingHorizontal: 16, paddingVertical: 6, borderWidth: 4, borderColor: '#111' },
  sharePlateTxt: { fontFamily: F.black, fontSize: 44, color: '#111' },
  shareDriver: { color: '#fff', fontFamily: F.black, fontSize: 28, marginTop: 18, letterSpacing: -0.5 },
  shareCo: { color: '#FFE4E1', fontFamily: F.bold, fontSize: 17, marginTop: 2 },
  shareCar: { color: '#FFC9C4', fontFamily: F.semi, fontSize: 13, marginTop: 6 },
  sharePlaceRow: { flexDirection: 'row', alignItems: 'baseline', gap: 10, marginTop: 18 },
  sharePlace: { color: '#FFD23F', fontFamily: F.black, fontSize: 34 },
  shareLine: { color: '#fff', fontFamily: F.bold, fontSize: 14, flex: 1 },
  shareEvent: { color: '#fff', fontFamily: F.heavy, fontSize: 14, marginTop: 'auto' },
  shareUrl: { color: '#FFC9C4', fontFamily: F.semi, fontSize: 11.5, marginTop: 3 },
});
