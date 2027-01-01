/**
 * Rally Hub fan app: live rally times, start lists, results and alerts.
 * Its own screens (no web pages); data comes from tracking.rally-hub.app.
 */
import { useEffect } from 'react';
import { Stack, router } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import * as Notifications from 'expo-notifications';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { StoreProvider, useStore } from '../lib/store';
import { targetFromUrl } from '../lib/push';
import { C } from '../components/theme';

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

export default function RootLayout() {
  useEffect(() => {
    const t = setTimeout(() => SplashScreen.hideAsync().catch(() => {}), 300);
    return () => clearTimeout(t);
  }, []);
  return (
    <SafeAreaProvider>
      <StoreProvider>
        <StatusBar style="light" />
        <AlertTaps />
        <Stack screenOptions={{ headerStyle: { backgroundColor: C.dark }, headerTintColor: '#fff', headerTitleStyle: { fontWeight: '800' }, contentStyle: { backgroundColor: C.bg } }}>
          <Stack.Screen name="(tabs)" options={{ headerShown: false }} />
          <Stack.Screen name="crew/[car]" options={{ title: 'Crew' }} />
        </Stack>
      </StoreProvider>
    </SafeAreaProvider>
  );
}
