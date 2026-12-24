/**
 * Rally Hub fan app (iPhone and Android).
 *
 * Opens fan.rally-hub.app inside the app, so everything on the fan site (welcome screen,
 * packages, countdown, start list, live results, map, viewing points) works here too, and
 * changes on the website show up in the app without a new app release.
 *
 * What the app adds:
 *  - native push notifications: "Get alerts" on the results page uses the phone's own
 *    notifications (window.RHNative.getPushToken), sent by the server through Expo
 *  - tapping a notification opens that stage's results
 *  - links to Google Maps, WhatsApp, phone numbers, etc. open in their own apps
 *  - Android back button, pull to refresh (iPhone), an offline screen with retry
 */
import { useCallback, useEffect, useRef, useState, type ComponentType, type RefAttributes } from 'react';
import { ActivityIndicator, BackHandler, Image, Linking, Platform, Pressable, StyleSheet, Text, View } from 'react-native';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import * as Notifications from 'expo-notifications';
import { AndroidImportance } from 'expo-notifications';
import * as Device from 'expo-device';
import Constants from 'expo-constants';
import NetInfo from '@react-native-community/netinfo';
import { WebView as RNWebView, type WebViewMessageEvent, type WebViewNavigation, type WebViewProps } from 'react-native-webview';
import type { ShouldStartLoadRequest } from 'react-native-webview/lib/WebViewTypes';

const HOME = 'https://fan.rally-hub.app/?app=1';
const RESULTS_BASE = 'https://results.rally-hub.app/';
// Pages that stay inside the app; everything else opens in its own app (Maps, WhatsApp, browser…)
const INSIDE = /^https:\/\/([a-z0-9-]+\.)*rally-hub\.app(\/|$|\?|#)/i;
const APP_VERSION = Constants.expoConfig?.version ?? '1.0.0';

// react-native-webview 14 types its class as WebView<P = undefined>, which makes the props `never`; type it plainly.
type WebViewRef = RNWebView<object>;
const WebView = RNWebView as unknown as ComponentType<WebViewProps & RefAttributes<WebViewRef>>;

SplashScreen.preventAutoHideAsync().catch(() => {});

// Show alerts while the app is open too
Notifications.setNotificationHandler({
  handleNotification: async () => ({ shouldShowBanner: true, shouldShowList: true, shouldPlaySound: true, shouldSetBadge: false }),
});

/** Asks for permission (once) and returns this phone's Expo push token. */
async function pushToken(): Promise<string> {
  if (!Device.isDevice) throw new Error('simulator');
  if (Platform.OS === 'android') {
    await Notifications.setNotificationChannelAsync('results', {
      name: 'Stage results', importance: AndroidImportance.HIGH, vibrationPattern: [0, 200, 120, 200], lightColor: '#E10600',
    });
  }
  let { status } = await Notifications.getPermissionsAsync();
  if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
  if (status !== 'granted') throw new Error('denied');
  const projectId = Constants.expoConfig?.extra?.eas?.projectId ?? Constants.easConfig?.projectId;
  return (await Notifications.getExpoPushTokenAsync(projectId ? { projectId } : undefined)).data;
}

// Runs in the page before the fan site's own scripts: tells the site it is inside the app.
const BRIDGE = `
(function () {
  if (window.RHNative) return;
  var n = 0, wait = {};
  window.__rhNativeReply = function (id, ok, value) { var w = wait[id]; if (!w) return; delete wait[id]; ok ? w[0](value) : w[1](new Error(value)); };
  function call(type) {
    return new Promise(function (res, rej) { var id = ++n; wait[id] = [res, rej];
      window.ReactNativeWebView.postMessage(JSON.stringify({ type: type, id: id })); });
  }
  window.RHNative = { app: true, platform: ${JSON.stringify(Platform.OS)}, version: ${JSON.stringify(APP_VERSION)},
    getPushToken: function () { return call('getPushToken'); } };
})();
true;`;

/** The page a notification should open (results of that stage), or null. */
function urlFromNotification(r: Notifications.NotificationResponse | null): string | null {
  const raw = r?.notification.request.content.data?.url;
  if (typeof raw !== 'string' || !raw) return null;
  const target = /^https?:/i.test(raw) ? raw : RESULTS_BASE + raw.replace(/^\//, '');
  return INSIDE.test(target) ? target + (target.includes('?') ? '&' : '?') + 't=' + Date.now() : null;
}

function openOutside(url: string) {
  Linking.openURL(url).catch(() => {});
}

function Main() {
  const web = useRef<WebViewRef>(null);
  // started by tapping a notification: open that stage's results straight away
  const [uri, setUri] = useState(() => urlFromNotification(Notifications.getLastNotificationResponse()) ?? HOME);
  const [canBack, setCanBack] = useState(false);
  const [failed, setFailed] = useState(false);
  const [loading, setLoading] = useState(true);
  const splashDone = useRef(false);

  const hideSplash = useCallback(() => {
    if (splashDone.current) return;
    splashDone.current = true;
    SplashScreen.hideAsync().catch(() => {});
  }, []);
  useEffect(() => { const t = setTimeout(hideSplash, 6000); return () => clearTimeout(t); }, [hideSplash]);

  // Tapping a notification while the app is running: open that stage's results
  useEffect(() => {
    const sub = Notifications.addNotificationResponseReceivedListener((r) => {
      const u = urlFromNotification(r);
      if (u) { setFailed(false); setUri(u); }
    });
    return () => sub.remove();
  }, []);

  // Android back button: back in the page history first
  useEffect(() => {
    if (Platform.OS !== 'android') return;
    const sub = BackHandler.addEventListener('hardwareBackPress', () => {
      if (canBack) { web.current?.goBack(); return true; }
      return false;
    });
    return () => sub.remove();
  }, [canBack]);

  // Back online after an error: try again by itself
  useEffect(() => NetInfo.addEventListener((s) => {
    if (failed && s.isConnected) { setFailed(false); web.current?.reload(); }
  }), [failed]);

  const onMessage = useCallback(async (e: WebViewMessageEvent) => {
    let m: { type?: string; id?: number };
    try { m = JSON.parse(e.nativeEvent.data); } catch { return; }
    if (m.type !== 'getPushToken' || typeof m.id !== 'number') return;
    let js: string;
    try { js = `window.__rhNativeReply(${m.id}, true, ${JSON.stringify(await pushToken())});`; }
    catch (err) { js = `window.__rhNativeReply(${m.id}, false, ${JSON.stringify((err as Error).message || 'failed')});`; }
    web.current?.injectJavaScript(js + 'true;');
  }, []);

  const onShouldStart = useCallback((req: ShouldStartLoadRequest) => {
    const url = req.url;
    if (url.startsWith('about:') || url.startsWith('data:') || url.startsWith('blob:')) return true;
    if (req.isTopFrame === false) return true;                 // embedded maps and videos inside the page
    if (INSIDE.test(url)) return true;
    if (/^intent:/i.test(url)) return false;                   // "open in Chrome" links are for the website only
    if (/^x-safari-/i.test(url)) return false;
    openOutside(url);                                          // Google Maps, WhatsApp, tel:, other sites
    return false;
  }, []);

  return (
    <SafeAreaView style={styles.root} edges={['top', 'bottom']}>
      <StatusBar style="dark" />
      {failed ? (
        <View style={styles.offline}>
          <Image source={require('./assets/splash-icon.png')} style={styles.offLogo} resizeMode="contain" />
          <Text style={styles.offTitle}>No connection</Text>
          <Text style={styles.offText}>Rally Hub needs the internet for live times and the map. Check your data or Wi-Fi.</Text>
          <Pressable style={styles.retry} onPress={() => { setFailed(false); setLoading(true); web.current?.reload(); }} accessibilityRole="button">
            <Text style={styles.retryText}>Try again</Text>
          </Pressable>
        </View>
      ) : null}
      <WebView
        ref={web}
        source={{ uri }}
        style={[styles.web, failed && styles.hidden]}
        applicationNameForUserAgent={`RallyHubFanApp/${APP_VERSION}`}
        injectedJavaScriptBeforeContentLoaded={BRIDGE}
        injectedJavaScriptBeforeContentLoadedForMainFrameOnly
        onMessage={onMessage}
        onShouldStartLoadWithRequest={onShouldStart}
        setSupportMultipleWindows={false}
        onOpenWindow={(e) => { const u = e.nativeEvent.targetUrl; if (INSIDE.test(u)) setUri(u); else openOutside(u); }}
        onNavigationStateChange={(s: WebViewNavigation) => setCanBack(s.canGoBack)}
        onLoadEnd={() => { setLoading(false); hideSplash(); }}
        onError={() => { setFailed(true); setLoading(false); hideSplash(); }}
        javaScriptEnabled
        domStorageEnabled
        sharedCookiesEnabled
        geolocationEnabled
        allowsInlineMediaPlayback
        allowsBackForwardNavigationGestures
        pullToRefreshEnabled
        mediaPlaybackRequiresUserAction
        decelerationRate="normal"
        bounces={false}
        overScrollMode="never"
        setBuiltInZoomControls={false}
        textZoom={100}
      />
      {loading && !failed ? <ActivityIndicator style={styles.spinner} color="#E10600" size="large" /> : null}
    </SafeAreaView>
  );
}

export default function App() {
  return (
    <SafeAreaProvider>
      <Main />
    </SafeAreaProvider>
  );
}

const styles = StyleSheet.create({
  root: { flex: 1, backgroundColor: '#ffffff' },
  web: { flex: 1, backgroundColor: '#ffffff' },
  hidden: { display: 'none' },
  spinner: { position: 'absolute', top: '50%', alignSelf: 'center' },
  offline: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 28, gap: 12 },
  offLogo: { width: 220, height: 80, marginBottom: 8 },
  offTitle: { fontSize: 22, fontWeight: '800', color: '#0f172a' },
  offText: { fontSize: 15, color: '#475569', textAlign: 'center', lineHeight: 21 },
  retry: { marginTop: 10, backgroundColor: '#E10600', borderRadius: 12, paddingVertical: 14, paddingHorizontal: 32 },
  retryText: { color: '#fff', fontSize: 16, fontWeight: '800' },
});
