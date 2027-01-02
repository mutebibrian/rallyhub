/**
 * Rally Hub fan app: live rally times, start lists, results, alerts and fan packages.
 * Its own screens (no web pages); data comes from tracking.rally-hub.app.
 */
import { useCallback, useEffect, useState } from 'react';
import { Stack, router } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import * as Notifications from 'expo-notifications';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { useFonts, Inter_400Regular, Inter_500Medium, Inter_600SemiBold, Inter_700Bold, Inter_800ExtraBold, Inter_900Black } from '@expo-google-fonts/inter';
import { StoreProvider, useStore } from '../lib/store';
import { MemberProvider, useMember } from '../lib/member';
import { targetFromUrl } from '../lib/push';
import { Splash } from '../components/Splash';
import { C, F } from '../components/theme';

SplashScreen.preventAutoHideAsync().catch(() => {});

// Show alerts while the app is open too
Notifications.setNotificationHandler({
  handleNotification: async () => ({ shouldShowBanner: true, shouldShowList: true, shouldPlaySound: true, shouldSetBadge: false }),
});

/** Tapping an alert opens that event's results (that stage, or the overall). */
function AlertTaps() {
  const { setEventId } = useStore();
  useEffect(() => {
    const open = (r: Notifications.NotificationResponse | null) => {
      const t = targetFromUrl(r?.notification.request.content.data?.url);
      if (!t) return;
      setEventId(t.event);
      router.navigate({ pathname: '/results', params: t.stage ? { stage: String(t.stage) } : { stage: 'overall' } });
    };
    Notifications.getLastNotificationResponseAsync().then(open).catch(() => {});
    const sub = Notifications.addNotificationResponseReceivedListener(open);
    return () => sub.remove();
  }, [setEventId]);
  return null;
}

/** First launch: the welcome screen with the free trial, once the splash has gone. */
function FirstWelcome({ splashGone }: { splashGone: boolean }) {
  const m = useMember();
  const [shown, setShown] = useState(false);
  useEffect(() => {
    if (!splashGone || !m.ready || shown || m.welcomed || m.isMember) return;
    const t = setTimeout(() => { setShown(true); router.push('/welcome'); }, 50);
    return () => clearTimeout(t);
  }, [splashGone, m.ready, m.welcomed, m.isMember, shown]);
  return null;
}

export default function RootLayout() {
  const [fontsLoaded, fontError] = useFonts({ Inter_400Regular, Inter_500Medium, Inter_600SemiBold, Inter_700Bold, Inter_800ExtraBold, Inter_900Black });
  const fontsReady = fontsLoaded || !!fontError;
  const [minTime, setMinTime] = useState(false);
  const [splashGone, setSplashGone] = useState(false);

  useEffect(() => {
    SplashScreen.hideAsync().catch(() => {});        // the animated splash below takes over at once
    const t = setTimeout(() => setMinTime(true), 1700);
    return () => clearTimeout(t);
  }, []);
  const gone = useCallback(() => setSplashGone(true), []);

  const header = { headerStyle: { backgroundColor: C.card }, headerTintColor: C.ink, headerShadowVisible: false,
    headerTitleStyle: { fontFamily: fontsReady ? F.heavy : undefined, fontWeight: '800' as const }, contentStyle: { backgroundColor: C.bg } };
  return (
    <SafeAreaProvider>
      <StoreProvider>
        <MemberProvider>
          <StatusBar style="dark" />
          <AlertTaps />
          {fontsReady ? (
            <Stack screenOptions={header}>
              <Stack.Screen name="(tabs)" options={{ headerShown: false }} />
              <Stack.Screen name="crew/[car]" options={{ title: 'Crew' }} />
              <Stack.Screen name="welcome" options={{ headerShown: false, animation: 'fade' }} />
              <Stack.Screen name="plans" options={{ title: 'Fan packages', animation: 'slide_from_bottom' }} />
              <Stack.Screen name="viewing" options={{ title: 'Viewing points' }} />
              <Stack.Screen name="card" options={{ title: 'Supporter card' }} />
              <Stack.Screen name="join" options={{ title: 'Join Rally Hub' }} />
              <Stack.Screen name="itinerary" options={{ title: 'Itinerary' }} />
              <Stack.Screen name="guide" options={{ title: 'Spectator guide' }} />
              <Stack.Screen name="spot/[id]" options={{ title: 'Viewing point' }} />
              <Stack.Screen name="safety" options={{ title: 'Safety and emergency' }} />
              <Stack.Screen name="splits" options={{ title: 'Split times' }} />
              <Stack.Screen name="compare" options={{ title: 'Compare two crews' }} />
              <Stack.Screen name="season" options={{ title: 'Championship' }} />
              <Stack.Screen name="profile" options={{ title: 'Profile' }} />
              <Stack.Screen name="settings" options={{ title: 'Settings' }} />
              <Stack.Screen name="community" options={{ title: 'Fan zone' }} />
              <Stack.Screen name="post/[id]" options={{ title: 'Announcement' }} />
            </Stack>
          ) : null}
          <FirstWelcome splashGone={splashGone} />
          {!splashGone ? <Splash done={fontsReady && minTime} onGone={gone} fontsReady={fontsReady} /> : null}
        </MemberProvider>
      </StoreProvider>
    </SafeAreaProvider>
  );
}
