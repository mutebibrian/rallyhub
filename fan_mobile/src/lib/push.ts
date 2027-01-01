/** Phone alerts: permission, this phone's push token, and the chosen settings per event. */
import { Platform } from 'react-native';
import * as Notifications from 'expo-notifications';
import { AndroidImportance } from 'expo-notifications';
import * as Device from 'expo-device';
import Constants from 'expo-constants';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { alertsSubscribe, alertsUnsubscribe } from './api';

export type AlertPrefs = { on: boolean; race: boolean; cars: 'all' | 'following' | 'none' };
export const defaultPrefs: AlertPrefs = { on: false, race: true, cars: 'all' };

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
  const token = await pushToken();
  const topics: ('cars' | 'event')[] = [];
  if (prefs.race) topics.push('event');
  if (prefs.cars !== 'none') topics.push('cars');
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
