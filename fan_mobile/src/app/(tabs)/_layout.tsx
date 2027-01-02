import type { ColorValue } from 'react-native';
import { Tabs } from 'expo-router/js-tabs';
import Ionicons from '@expo/vector-icons/Ionicons';
import { C, F } from '../../components/theme';

type IconName = keyof typeof Ionicons.glyphMap;
const icon = (on: IconName, off: IconName) =>
  function TabIcon({ color, focused, size }: { color: ColorValue; focused: boolean; size: number }) {
    return <Ionicons name={focused ? on : off} size={size - 2} color={typeof color === 'string' ? color : undefined} />;
  };

export default function TabsLayout() {
  return (
    <Tabs screenOptions={{
      headerShown: false,
      tabBarActiveTintColor: C.red,
      tabBarInactiveTintColor: '#7C8597',
      tabBarStyle: { backgroundColor: '#fff', borderTopColor: C.line },
      tabBarLabelStyle: { fontSize: 11, fontFamily: F.bold },
      sceneStyle: { backgroundColor: C.bg },
    }}>
      <Tabs.Screen name="index" options={{ title: 'Home', tabBarIcon: icon('flag', 'flag-outline') }} />
      <Tabs.Screen name="live" options={{ title: 'Live', tabBarIcon: icon('pulse', 'pulse-outline') }} />
      <Tabs.Screen name="results" options={{ title: 'Results', tabBarIcon: icon('trophy', 'trophy-outline') }} />
      <Tabs.Screen name="map" options={{ title: 'Live map', tabBarIcon: icon('map', 'map-outline') }} />
      <Tabs.Screen name="more" options={{ title: 'More', tabBarIcon: icon('grid', 'grid-outline') }} />
      <Tabs.Screen name="start-list" options={{ href: null }} />
      <Tabs.Screen name="alerts" options={{ href: null }} />
      <Tabs.Screen name="events" options={{ href: null }} />
    </Tabs>
  );
}
