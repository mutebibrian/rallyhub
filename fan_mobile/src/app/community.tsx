/**
 * Fan zone: polls (favourite driver, fan of the rally…), the photo of the event and fans' photos.
 * Anyone can look; fan members vote and send photos. Photos show only after the organisers have checked them,
 * and fan opinions stay apart from the official results.
 */
import { useCallback, useEffect, useState } from 'react';
import { Image, Platform, Pressable, RefreshControl, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import * as ImagePicker from 'expo-image-picker';
import Ionicons from '@expo/vector-icons/Ionicons';
import { fanSend, hub, type Poll } from '../lib/api';
import { useStore } from '../lib/store';
import { useMember } from '../lib/member';
import { C, F, shadow } from '../components/theme';
import { Button, Card, Empty, Loading, NetImage, SectionTitle } from '../components/ui';
import { useHub } from '../components/hub';

export default function Community() {
  const { eventId } = useStore();
  const m = useMember();
  const hd = useHub(eventId);
  const [polls, setPolls] = useState<{ ev: number; list: Poll[] } | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [shot, setShot] = useState<ImagePicker.ImagePickerAsset | null>(null);
  const [caption, setCaption] = useState('');
  const [name, setName] = useState(m.contact.name ?? '');
  const [sending, setSending] = useState(false);

  const loadPolls = useCallback(async () => {
    if (!eventId) return;
    try { setPolls({ ev: eventId, list: (await hub.polls(eventId, m.token)).data.polls }); } catch { /* keep the last list */ }
  }, [eventId, m.token]);
  useEffect(() => { const t = setTimeout(loadPolls, 0); return () => clearTimeout(t); }, [loadPolls]);

  const join = () => router.push(m.trialUsed ? '/plans' : '/welcome');
  const vote = async (p: Poll, i: number) => {
    if (!m.isMember) return join();
    setBusy(p.id); setMsg(null);
    try { await fanSend.vote(m.token, p.id, i); await loadPolls(); } catch (e) { setMsg({ ok: false, text: e instanceof Error ? e.message : 'Could not vote.' }); } finally { setBusy(null); }
  };
  const pick = async (camera: boolean) => {
    if (!m.isMember) return join();
    const perm = camera ? await ImagePicker.requestCameraPermissionsAsync() : { granted: true };
    if (!perm.granted) { setMsg({ ok: false, text: 'Allow Rally Hub to use the camera in your phone settings.' }); return; }
    const opt: ImagePicker.ImagePickerOptions = { mediaTypes: ['images'], quality: 0.8, allowsEditing: true };
    const r = camera ? await ImagePicker.launchCameraAsync(opt) : await ImagePicker.launchImageLibraryAsync(opt);
    if (!r.canceled && r.assets[0]) { setShot(r.assets[0]); setMsg(null); }
  };
  const sendPhoto = async () => {
    if (!shot || !eventId) return;
    setSending(true); setMsg(null);
    try {
      const type = shot.mimeType ?? 'image/jpeg';
      const file = Platform.OS === 'web' && shot.file ? shot.file : { uri: shot.uri, name: shot.fileName ?? 'rally.jpg', type };
      const r = await fanSend.photo(m.token, eventId, name.trim(), caption.trim(), file);
      setMsg({ ok: true, text: r.message }); setShot(null); setCaption('');
    } catch (e) {
      setMsg({ ok: false, text: e instanceof Error ? e.message : 'Could not send the photo.' });
    } finally { setSending(false); }
  };

  const list = polls && polls.ev === eventId ? polls.list : null;
  const photos = hd.data?.photos ?? [];
  const awards = photos.filter((p) => p.award);
  const rest = photos.filter((p) => !p.award);

  return (
    <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingTop: 0, paddingBottom: 40 }}
      refreshControl={<RefreshControl refreshing={hd.refreshing} onRefresh={() => { hd.refresh(); loadPolls(); }} colors={[C.red]} />}>
      {msg ? (
        <View style={[st.msg, { backgroundColor: msg.ok ? C.greenSoft : C.redSoft }]}>
          <Ionicons name={msg.ok ? 'checkmark-circle' : 'alert-circle'} size={18} color={msg.ok ? C.green : C.red} />
          <Text style={[st.msgTxt, { color: msg.ok ? '#14532D' : '#7F1D1D' }]}>{msg.text}</Text>
        </View>
      ) : null}

      {awards.length ? (
        <>
          <SectionTitle>Winners</SectionTitle>
          {awards.map((p) => (
            <View key={p.id} style={st.award}>
              <NetImage uri={p.url} style={st.awardImg} label={p.caption} />
              <View style={st.awardBar}>
                <Ionicons name="trophy" size={16} color={C.gold} />
                <Text style={st.awardTxt}>{p.award === 'photo' ? 'Photo of the event' : 'Fan of the rally'} · {p.name || 'Fan'}</Text>
              </View>
              {p.caption ? <Text style={st.cap}>{p.caption}</Text> : null}
            </View>
          ))}
        </>
      ) : null}

      <SectionTitle>Polls</SectionTitle>
      {!list ? <Loading /> : !list.length ? <Card><Text style={st.muted}>No polls open right now.</Text></Card> : list.map((p) => {
        const show = p.votes !== null && (p.mine !== null || !p.open);
        return (
          <Card key={p.id} style={{ marginBottom: 10 }}>
            <Text style={st.pollKind}>{p.kind_label.toUpperCase()}{p.open ? '' : ' · CLOSED'}</Text>
            <Text style={st.q}>{p.question}</Text>
            {p.options.map((o, i) => {
              const n = p.votes?.[i] ?? 0; const pct = p.total ? Math.round((n * 100) / p.total) : 0;
              const mine = p.mine === i;
              return (
                <Pressable key={i} disabled={!p.open || busy === p.id} onPress={() => vote(p, i)} style={[st.opt, mine && st.optMine]} accessibilityRole="radio" accessibilityState={{ checked: mine }}>
                  {show ? <View style={[st.bar, { width: `${pct}%` }]} /> : null}
                  <Ionicons name={mine ? 'checkmark-circle' : 'ellipse-outline'} size={18} color={mine ? C.red : C.faint} />
                  <Text style={st.optTxt} numberOfLines={2}>{o.text}</Text>
                  {show ? <Text style={st.pct}>{pct}%</Text> : null}
                </Pressable>
              );
            })}
            <Text style={st.muted}>{p.total} vote{p.total === 1 ? '' : 's'}{!m.isMember && p.open ? ' · fan members can vote' : p.open && p.mine !== null ? ' · tap another answer to change your vote' : ''}</Text>
          </Card>
        );
      })}

      <SectionTitle>Send your photo</SectionTitle>
      <Card>
        <Text style={st.muted}>Your best shot of the rally could be the Photo of the Event. The organisers check every photo before it shows here.</Text>
        {shot ? (
          <>
            <Image source={{ uri: shot.uri }} style={st.preview} />
            <TextInput value={name} onChangeText={setName} placeholder="Your name (shown with the photo)" style={st.input} maxLength={40} placeholderTextColor={C.faint} />
            <TextInput value={caption} onChangeText={setCaption} placeholder="Where and what? e.g. #38 at the Bujagali hairpin" style={st.input} maxLength={200} placeholderTextColor={C.faint} />
            <View style={st.row2}>
              <Button title={sending ? 'Sending…' : 'Send photo'} icon="send" disabled={sending} style={{ flex: 1 }} onPress={sendPhoto} />
              <Button title="Cancel" kind="light" onPress={() => setShot(null)} />
            </View>
          </>
        ) : (
          <View style={st.row2}>
            <Button title="Take a photo" icon="camera" style={{ flex: 1 }} onPress={() => pick(true)} />
            <Button title="From gallery" icon="images" kind="light" style={{ flex: 1 }} onPress={() => pick(false)} />
          </View>
        )}
      </Card>

      {rest.length ? (
        <>
          <SectionTitle>Fans’ photos</SectionTitle>
          <View style={st.grid}>
            {rest.map((p) => (
              <View key={p.id} style={st.tile}>
                <NetImage uri={p.url} style={st.tileImg} label={p.caption} />
                <Text style={st.tileTxt} numberOfLines={1}>{p.name || 'Fan'}{p.caption ? ` · ${p.caption}` : ''}</Text>
              </View>
            ))}
          </View>
        </>
      ) : hd.data && !awards.length ? <Empty icon="camera-outline" title="No photos yet" text="Be the first: send your photo of the rally." /> : null}
      <Text style={st.foot}>Fan polls and photos are fans’ opinions. They have nothing to do with the official results.</Text>
    </ScrollView>
  );
}

const st = StyleSheet.create({
  msg: { flexDirection: 'row', alignItems: 'center', gap: 8, padding: 12, borderRadius: 12, marginTop: 12 },
  msgTxt: { flex: 1, fontFamily: F.semi, fontSize: 13 },
  award: { backgroundColor: C.card, borderRadius: 18, overflow: 'hidden', marginBottom: 10, ...shadow },
  awardImg: { width: '100%', height: 230, backgroundColor: C.line },
  awardBar: { flexDirection: 'row', alignItems: 'center', gap: 8, padding: 12, paddingBottom: 4 },
  awardTxt: { fontFamily: F.heavy, fontSize: 14, color: C.ink },
  cap: { fontFamily: F.regular, fontSize: 13, color: C.mute, paddingHorizontal: 12, paddingBottom: 12 },
  pollKind: { fontFamily: F.heavy, fontSize: 10.5, color: C.red, letterSpacing: 1 },
  q: { fontFamily: F.heavy, fontSize: 16, color: C.ink, marginTop: 4, marginBottom: 8 },
  opt: { flexDirection: 'row', alignItems: 'center', gap: 10, borderWidth: 1, borderColor: C.line, borderRadius: 12, padding: 11, marginBottom: 7, overflow: 'hidden' },
  optMine: { borderColor: C.red },
  bar: { position: 'absolute', left: 0, top: 0, bottom: 0, backgroundColor: C.redSoft },
  optTxt: { flex: 1, fontFamily: F.semi, fontSize: 14, color: C.ink },
  pct: { fontFamily: F.heavy, fontSize: 13, color: C.ink2 },
  muted: { fontFamily: F.regular, fontSize: 12.5, color: C.mute, lineHeight: 18 },
  preview: { width: '100%', height: 220, borderRadius: 12, marginTop: 12, backgroundColor: C.line },
  input: { borderWidth: 1, borderColor: C.line, borderRadius: 12, padding: 12, marginTop: 10, fontFamily: F.regular, fontSize: 14, color: C.ink, backgroundColor: '#fff' },
  row2: { flexDirection: 'row', gap: 10, marginTop: 12 },
  grid: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  tile: { width: '48%', flexGrow: 1, backgroundColor: C.card, borderRadius: 14, overflow: 'hidden', ...shadow },
  tileImg: { width: '100%', height: 130, backgroundColor: C.line },
  tileTxt: { fontFamily: F.semi, fontSize: 12, color: C.mute, padding: 8 },
  foot: { fontFamily: F.regular, fontSize: 12, color: C.faint, marginTop: 18, textAlign: 'center' },
});
