/** Opening screen: the logo zooms in, the name and a loading bar appear, then it fades into the app. */
import { useEffect, useState } from 'react';
import { Animated, Easing, Image, StyleSheet, Text, View } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { C } from './theme';

export function Splash({ done, onGone, fontsReady }: { done: boolean; onGone: () => void; fontsReady: boolean }) {
  const [logo] = useState(() => new Animated.Value(0));
  const [words] = useState(() => new Animated.Value(0));
  const [bar] = useState(() => new Animated.Value(0));
  const [out] = useState(() => new Animated.Value(1));

  useEffect(() => {
    Animated.sequence([
      Animated.spring(logo, { toValue: 1, friction: 6, tension: 60, useNativeDriver: true }),
      Animated.timing(words, { toValue: 1, duration: 380, easing: Easing.out(Easing.cubic), useNativeDriver: true }),
    ]).start();
    Animated.timing(bar, { toValue: 1, duration: 1500, easing: Easing.inOut(Easing.cubic), useNativeDriver: false }).start();
  }, [logo, words, bar]);

  useEffect(() => {
    if (!done) return;
    Animated.timing(out, { toValue: 0, duration: 380, easing: Easing.in(Easing.quad), useNativeDriver: true }).start(() => onGone());
  }, [done, out, onGone]);

  const ff = (f: string) => (fontsReady ? { fontFamily: f } : null);
  return (
    <Animated.View style={[StyleSheet.absoluteFill, st.wrap, { opacity: out }]} pointerEvents={done ? 'none' : 'auto'}>
      <LinearGradient colors={['#FFFFFF', '#FFF3F2']} style={StyleSheet.absoluteFill} />
      <View style={st.center}>
        <Animated.View style={{ transform: [{ scale: logo.interpolate({ inputRange: [0, 1], outputRange: [0.5, 1] }) }], opacity: logo }}>
          <Image source={require('../../assets/logo-wide.png')} style={st.wide} resizeMode="contain" />
        </Animated.View>
        <Animated.View style={{ alignItems: 'center', opacity: words, transform: [{ translateY: words.interpolate({ inputRange: [0, 1], outputRange: [14, 0] }) }] }}>
          <Text style={[st.tag, ff('Inter_600SemiBold')]}>Live rally times · results · alerts</Text>
        </Animated.View>
        <View style={st.track}>
          <Animated.View style={[st.fill, { width: bar.interpolate({ inputRange: [0, 1], outputRange: ['0%', '100%'] }) }]} />
        </View>
      </View>
      <Checkers />
    </Animated.View>
  );
}

/** Chequered flag strip along the bottom. */
function Checkers() {
  return (
    <View style={st.checks}>
      {[0, 1].map((row) => (
        <View key={row} style={{ flexDirection: 'row' }}>
          {Array.from({ length: 40 }, (_, i) => <View key={i} style={[st.sq, { backgroundColor: (i + row) % 2 ? C.ink : '#fff' }]} />)}
        </View>
      ))}
    </View>
  );
}

const st = StyleSheet.create({
  wide: { width: 290, height: 93 },
  wrap: { zIndex: 100, backgroundColor: '#fff' },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 18, paddingBottom: 40 },
  tag: { fontSize: 15, color: C.mute, marginTop: 14, fontWeight: '600' },
  track: { width: 160, height: 5, borderRadius: 3, backgroundColor: '#F1D4D2', overflow: 'hidden', marginTop: 10 },
  fill: { height: 5, borderRadius: 3, backgroundColor: C.red },
  checks: { position: 'absolute', bottom: 0, left: 0, right: 0, overflow: 'hidden' },
  sq: { width: 14, height: 14 },
});
