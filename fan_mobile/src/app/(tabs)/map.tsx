/** Live map: stage roads, viewing points, spectator roads and areas, and (while the event runs) every car. Members only. */
import { useCallback, useEffect, useRef, useState, type ComponentType, type Ref } from 'react';
import { AppState, Linking, Pressable, StyleSheet, Text, View } from 'react-native';
import { WebView, type WebViewMessageEvent, type WebViewProps } from 'react-native-webview';
import { router, useFocusEffect, useLocalSearchParams } from 'expo-router';
import Ionicons from '@expo/vector-icons/Ionicons';
import { api, keys, type LiveCars } from '../../lib/api';
import { MAP_HTML } from '../../lib/mapHtml';
import { useData } from '../../lib/useData';
import { useStore } from '../../lib/store';
import { useMember } from '../../lib/member';
import { C, F, shadow } from '../../components/theme';
import { Locked, OfflineNote, TopBar } from '../../components/ui';
// the package's class typings don't match this React version; same component, plain props
const WV = WebView as unknown as ComponentType<WebViewProps & { ref?: Ref<WebView> }>;

export default function MapScreen() {
  const { eventId, event, following } = useStore();
  const m = useMember();
  const params = useLocalSearchParams<{ lat?: string; lng?: string }>();
  const web = useRef<WebView>(null);
  const [ready, setReady] = useState(false);
  const [live, setLive] = useState<LiveCars | null>(null);
  const [focused, setFocused] = useState(false);
  const loader = useCallback(() => api.map(eventId as number), [eventId]);
  const md = useData(eventId && m.isMember ? keys.map(eventId) : null, eventId && m.isMember ? loader : null);

  const js = (code: string) => web.current?.injectJavaScript(code + ';true;');

  useEffect(() => { if (ready && md.data) js('rh.setData(' + JSON.stringify(md.data) + ')'); }, [ready, md.data]);
  useEffect(() => { if (ready && live) js('rh.setCars(' + JSON.stringify(live.cars) + ',' + JSON.stringify(following) + ')'); }, [ready, live, following]);
  useEffect(() => {
    if (ready && params.lat && params.lng) js(`rh.focus(${Number(params.lat)},${Number(params.lng)},16)`);
  }, [ready, params.lat, params.lng]);

  useFocusEffect(useCallback(() => { setFocused(true); return () => setFocused(false); }, []));

  // cars every 5 seconds while this screen is open and the event runs
  const running = event?.state === 'live' || event?.state === 'today';
  useEffect(() => {
    if (!focused || !running || !eventId || !m.isMember || !m.token) return;
    let alive = true;
    const tick = () => {
      if (AppState.currentState !== 'active') return;
      api.cars(eventId, m.token).then((j) => { if (alive) setLive(j); }).catch(() => {});
    };
    tick();
    const t = setInterval(tick, 5000);
    return () => { alive = false; clearInterval(t); };
  }, [focused, running, eventId, m.isMember, m.token]);

  const onMessage = (e: WebViewMessageEvent) => {
    try {
      const msg = JSON.parse(e.nativeEvent.data) as { ready?: boolean; nav?: [number, number]; car?: string };
      if (msg.ready) setReady(true);
      if (msg.nav) Linking.openURL(`https://www.google.com/maps/dir/?api=1&destination=${msg.nav[0]},${msg.nav[1]}`);
      if (msg.car) router.push(`/crew/${msg.car}`);
    } catch { /* not ours */ }
  };

  if (!m.isMember) {
    return (
      <View style={st.fill}>
        <TopBar title="Live map" subtitle={event?.name} />
        <Locked title="The live map is for fan members" text="Every car moving on the stage map, the stage roads, and the best viewing points with directions."
          cta={m.trialUsed ? 'See the fan packages' : `Start my ${m.plans?.trial_days ?? 10}-day free trial`} onPress={() => router.push(m.trialUsed ? '/plans' : '/welcome')} />
      </View>
    );
  }

  const views = md.data?.spots.filter((s) => s.kind === 'view').length ?? 0;
  const status = !running ? (event?.state === 'upcoming' ? 'Cars appear here when the event starts' : 'Event finished · stage roads and viewing points')
    : live ? `${live.cars.length} car${live.cars.length === 1 ? '' : 's'} live · updates every 5 s` : 'Looking for cars…';
  return (
    <View style={st.fill}>
      <TopBar title="Live map" subtitle={event?.name} />
      {md.cached ? <OfflineNote savedAt={md.savedAt} /> : null}
      <View style={{ flex: 1 }}>
        <WV ref={web} source={{ html: MAP_HTML, baseUrl: 'https://rally-hub.app/' }} originWhitelist={['*']} onMessage={onMessage}
          style={{ flex: 1 }} javaScriptEnabled domStorageEnabled setSupportMultipleWindows={false} />
        {md.data && !md.data.routes.length && !views ? (
          <View style={[st.banner, st.top]}><Text style={st.bannerTxt}>The stage map for this event isn&apos;t published yet.</Text></View>
        ) : null}
        <View style={[st.banner, st.bottom]}>
          <View style={[st.dot, { backgroundColor: running && live?.cars.length ? C.red : C.faint }]} />
          <Text style={st.bannerTxt} numberOfLines={1}>{status}</Text>
        </View>
        <View style={st.legend}>
          <Leg color={C.red} text="On stage" /><Leg color="#F59E0B" text="Stopped on stage" /><Leg color="#64748B" text="On the road" /><Leg color="#16A34A" text="Viewing point" />
        </View>
        {views ? (
          <Pressable style={st.vpBtn} onPress={() => router.push('/viewing')}>
            <Ionicons name="eye" size={18} color="#fff" /><Text style={st.vpTxt}>Viewing points · {views}</Text>
          </Pressable>
        ) : null}
      </View>
    </View>
  );
}

function Leg({ color, text }: { color: string; text: string }) {
  return <View style={st.leg}><View style={[st.legDot, { backgroundColor: color }]} /><Text style={st.legTxt}>{text}</Text></View>;
}

const st = StyleSheet.create({
  fill: { flex: 1, backgroundColor: C.bg },
  banner: { position: 'absolute', left: 12, right: 12, backgroundColor: 'rgba(255,255,255,0.96)', borderRadius: 12, paddingHorizontal: 12, paddingVertical: 9, flexDirection: 'row', alignItems: 'center', gap: 8, ...shadow },
  top: { top: 10 },
  bottom: { bottom: 64 },
  bannerTxt: { fontFamily: F.semi, fontSize: 13, color: C.ink, flex: 1 },
  dot: { width: 8, height: 8, borderRadius: 4 },
  legend: { position: 'absolute', top: 10, right: 10, backgroundColor: 'rgba(255,255,255,0.94)', borderRadius: 10, padding: 8, gap: 4, ...shadow },
  leg: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  legDot: { width: 10, height: 10, borderRadius: 5 },
  legTxt: { fontFamily: F.medium, fontSize: 11, color: C.ink2 },
  vpBtn: { position: 'absolute', left: 12, right: 12, bottom: 12, height: 44, borderRadius: 12, backgroundColor: '#16A34A', flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, ...shadow },
  vpTxt: { color: '#fff', fontFamily: F.bold, fontSize: 15 },
});
