/** Phone alerts: permission, this phone's push token, and the chosen settings per event. */
import { Platform } from 'react-native';
import * as Notifications from 'expo-notifications';
import { AndroidImportance } from 'expo-notifications';
import * as Device from 'expo-device';
import Constants from 'expo-constants';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { alertsSubscribe, alertsUnsubscribe } from './api';

export type AlertPrefs = { on: boolean; race: boolean; cars: 'all' | 'following' | 'none'; lead: boolean; news: boolean };
export const defaultPrefs: AlertPrefs = { on: false, race: true, cars: 'all', lead: true, news: true };

/** False while this build can't receive alerts (Android build made without Firebase). */
export function alertsAvailable(): boolean {
  const ready = Constants.expoConfig?.extra?.pushReady as { android?: boolean; ios?: boolean } | undefined;
  if (!ready) return true;
  return Platform.OS === 'android' ? !!ready.android : Platform.OS === 'ios' ? ready.ios !== false : true;
}

/** Turns technical errors into a sentence a fan understands. */
export function friendlyError(e: unknown): string {
  const m = e instanceof Error ? e.message : '';
  if (/firebase|googleServicesFile|FirebaseApp|fcm/i.test(m)) return 'Phone alerts are not ready in this version of the app yet. Update the app from rally-hub.app/app soon.';
  if (/aps-environment|entitlement/i.test(m)) return 'Phone alerts on iPhone need the App Store or TestFlight version of Rally Hub. This copy was installed another way, so Apple does not allow it to receive alerts. Everything else works.';
  if (/network|fetch|timeout|abort/i.test(m)) return "Couldn't save. Check your connection and try again.";
  return m ? `Couldn't save: ${m}` : "Couldn't save. Check your connection and try again.";
}

/** Asks for permission (once) and returns this phone's Expo push token. */
export async function pushToken(): Promise<string> {
  if (!Device.isDevice) throw new Error('Alerts work on a phone, not on a simulator.');
  if (Platform.OS === 'android') {
    await Notifications.setNotificationChannelAsync('results', {
      name: 'Stage results', importance: AndroidImportance.HIGH, vibrationPattern: [0, 200, 120, 200], lightColor: '#E10600',
    });
  }
  let { status } = await Notifications.getPermissionsAsync();
  if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
  if (status !== 'granted') throw new Error('Notifications are switched off for Rally Hub in your phone settings.');
  const projectId = Constants.expoConfig?.extra?.eas?.projectId ?? Constants.easConfig?.projectId;
  return (await Notifications.getExpoPushTokenAsync(projectId ? { projectId } : undefined)).data;
}

export async function loadPrefs(eventId: number): Promise<AlertPrefs> {
  const raw = await AsyncStorage.getItem('rh:alerts:' + eventId).catch(() => null);
  return raw ? { ...defaultPrefs, ...(JSON.parse(raw) as AlertPrefs) } : defaultPrefs;
}

/** Saves the settings on the phone and on the server. */
export async function savePrefs(eventId: number, prefs: AlertPrefs, following: string[]): Promise<void> {
  if (!alertsAvailable()) throw new Error('firebase');
  const token = await pushToken();
  const topics: ('cars' | 'event' | 'lead' | 'news')[] = [];
  if (prefs.race) topics.push('event');
  if (prefs.cars !== 'none') topics.push('cars');
  if (prefs.lead) topics.push('lead');
  if (prefs.news) topics.push('news');
  if (!prefs.on || topics.length === 0) {
    await alertsUnsubscribe(token, eventId);
  } else {
    const cars = prefs.cars === 'following' ? (following.length ? following : ['0']) : '*';
    await alertsSubscribe({ token, platform: Platform.OS, event_id: eventId, cars, topics });
  }
  await AsyncStorage.setItem('rh:alerts:' + eventId, JSON.stringify(prefs));
}

/** Where an alert should open: results of that event (and stage). */
export function targetFromUrl(url: unknown): { event: number; stage?: number; overall?: boolean } | null {
  if (typeof url !== 'string' || !url) return null;
  const ev = /[?&]event_id=(\d+)/.exec(url);
  if (!ev) return null;
  const st = /[?&]section_id=(\d+)/.exec(url);
  return { event: Number(ev[1]), stage: st ? Number(st[1]) : undefined, overall: /view=overall/.test(url) };
}
