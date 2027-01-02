/** An official announcement, with fans' comments (checked by the organisers before they show). */
import { useCallback, useEffect, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { fanSend, hub, type FanComment } from '../../lib/api';
import { useStore } from '../../lib/store';
import { useMember } from '../../lib/member';
import { C, F } from '../../components/theme';
import { Button, Card, Empty, Loading, SectionTitle } from '../../components/ui';
import { useHub, when } from '../../components/hub';

export default function PostScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const { eventId } = useStore();
  const m = useMember();
  const hd = useHub(eventId);
  const [comments, setComments] = useState<FanComment[] | null>(null);
  const [body, setBody] = useState('');
  const [name, setName] = useState(m.contact.name ?? '');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

  const load = useCallback(async () => { try { setComments((await hub.comments(Number(id))).data.comments); } catch { setComments([]); } }, [id]);
  useEffect(() => { const t = setTimeout(load, 0); return () => clearTimeout(t); }, [load]);

  if (!hd.data) return hd.error ? <Empty icon="cloud-offline-outline" title="Couldn't load" /> : <Loading />;
  const p = hd.data.posts.find((x) => String(x.id) === String(id));
  if (!p) return <Empty icon="megaphone-outline" title="This announcement is no longer shown" />;

  const send = async () => {
    if (!m.isMember) { router.push(m.trialUsed ? '/plans' : '/welcome'); return; }
    setBusy(true); setMsg(null);
    try { const r = await fanSend.comment(m.token, p.id, name.trim(), body.trim()); setMsg({ ok: true, text: r.message }); setBody(''); }
    catch (e) { setMsg({ ok: false, text: e instanceof Error ? e.message : 'Could not send.' }); } finally { setBusy(false); }
  };

  return (
    <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView style={{ flex: 1, backgroundColor: C.bg }} contentContainerStyle={{ padding: 14, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <Stack.Screen options={{ title: p.label }} />
        <Card>
          <Text style={st.lbl}>{p.label.toUpperCase()} · {when(p.at)}</Text>
          <Text style={st.title}>{p.title}</Text>
          {p.body ? <Text style={st.body}>{p.body}</Text> : null}
          <Text style={st.src}>From the rally organisers</Text>
        </Card>
        {p.comments_on ? (
          <>
            <SectionTitle>Fans’ comments</SectionTitle>
            {!comments ? <Loading /> : comments.length ? comments.map((c) => (
              <View key={c.id} style={st.c}>
                <Text style={st.cName}>{c.name} <Text style={st.cAt}>· {when(c.at)}</Text></Text>
                <Text style={st.cBody}>{c.body}</Text>
              </View>
            )) : <Text style={st.muted}>No comments yet.</Text>}
            <Card style={{ marginTop: 12 }}>
              <TextInput value={name} onChangeText={setName} placeholder="Your name" style={st.input} maxLength={40} placeholderTextColor={C.faint} />
              <TextInput value={body} onChangeText={setBody} placeholder={m.isMember ? 'Write a comment…' : 'Fan members can comment'} style={[st.input, { minHeight: 70, textAlignVertical: 'top' }]}
                multiline maxLength={600} editable={m.isMember} placeholderTextColor={C.faint} />
              <Button title={m.isMember ? (busy ? 'Sending…' : 'Send comment') : 'Become a fan member to comment'} icon="chatbubble" disabled={busy || (m.isMember && body.trim().length < 2)} onPress={send} style={{ marginTop: 10 }} />
              {msg ? <Text style={[st.muted, { color: msg.ok ? C.green : C.red, marginTop: 8 }]}>{msg.text}</Text> : null}
              <Text style={[st.muted, { marginTop: 8 }]}>Comments show after the organisers have checked them. Be respectful.</Text>
            </Card>
          </>
        ) : null}
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const st = StyleSheet.create({
  lbl: { fontFamily: F.heavy, fontSize: 11, color: C.red, letterSpacing: 1 },
  title: { fontFamily: F.black, fontSize: 20, color: C.ink, marginTop: 6 },
  body: { fontFamily: F.regular, fontSize: 15, color: C.ink2, marginTop: 8, lineHeight: 22 },
  src: { fontFamily: F.semi, fontSize: 12, color: C.faint, marginTop: 12 },
  c: { backgroundColor: C.card, borderRadius: 14, padding: 12, marginBottom: 8 },
  cName: { fontFamily: F.bold, fontSize: 13.5, color: C.ink },
  cAt: { fontFamily: F.regular, color: C.faint, fontSize: 12 },
  cBody: { fontFamily: F.regular, fontSize: 14, color: C.ink2, marginTop: 3, lineHeight: 19 },
  muted: { fontFamily: F.regular, fontSize: 12.5, color: C.mute },
  input: { borderWidth: 1, borderColor: C.line, borderRadius: 12, padding: 12, marginTop: 8, fontFamily: F.regular, fontSize: 14, color: C.ink, backgroundColor: '#fff' },
});
