'use client';

import { FormEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Axios from 'axios';
import API from '../api/API';
import TypingIndicator from './TypingIndicator';
import { useSupportRealtime, useSupportTyping, useSupportTypingIndicators } from '../lib/support-realtime';

type ChatPanel = 'member' | 'tenant-admin';

type SupportMessage = {
  id: number;
  author_role: string;
  body: string;
  created_at: string;
  author: {name: string; username: string} | null;
};

type Conversation = {
  id: number;
  subject: string;
  status: string;
  messages_count?: number;
  messages?: SupportMessage[];
  creator?: {name: string; username: string} | null;
};

type ConversationPage = {
  data: Conversation[];
  current_page: number;
  last_page: number;
  total: number;
};

const EMPTY_PAGE: ConversationPage = {data: [], current_page: 1, last_page: 1, total: 0};

function isConversationPage(value: unknown): value is ConversationPage {
  if (!value || typeof value !== 'object') return false;
  const page = value as Record<string, unknown>;

  return Array.isArray(page.data)
    && typeof page.current_page === 'number'
    && typeof page.last_page === 'number'
    && typeof page.total === 'number';
}

function isConversation(value: unknown): value is Conversation {
  return !!value
    && typeof value === 'object'
    && Number.isInteger((value as Conversation).id)
    && Array.isArray((value as Conversation).messages);
}

export default function SupportChat({panel}: {panel: ChatPanel}) {
  const isMember = panel === 'member';
  const [conversations, setConversations] = useState<ConversationPage>(EMPTY_PAGE);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [activeConversation, setActiveConversation] = useState<Conversation | null>(null);
  const [subject, setSubject] = useState('');
  const [firstMessage, setFirstMessage] = useState('');
  const [reply, setReply] = useState('');
  const [composing, setComposing] = useState(false);
  const [loading, setLoading] = useState(true);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [tenantSlug, setTenantSlug] = useState('');
  const messagesEndRef = useRef<HTMLDivElement>(null);
  const conversationLoadVersionRef = useRef(0);
  const {typingByConversation, handleTyping} = useSupportTypingIndicators(isMember ? 'user' : 'admin');

  const conversationsEndpoint = isMember
    ? API.MemberSupportConversations
    : API.TenantMemberConversations;

  const loadConversations = useCallback(async () => {
    const {data} = await Axios.get(conversationsEndpoint);
    if (!isConversationPage(data)) throw new Error('The chat inbox response was invalid.');
    setConversations(data);
    return data;
  }, [conversationsEndpoint]);

  const loadConversation = useCallback(async (id: number) => {
    const requestVersion = ++conversationLoadVersionRef.current;
    const endpoint = isMember
      ? `${API.MemberSupportConversations}/${id}`
      : `${API.TenantMemberConversations}/${id}`;
    const {data} = await Axios.get(endpoint);
    if (!isConversation(data)) throw new Error('The conversation response was invalid.');
    if (requestVersion === conversationLoadVersionRef.current) setActiveConversation(data);
  }, [isMember]);

  useEffect(() => {
    const match = window.location.pathname.match(/^\/t\/([^/]+)/);
    setTenantSlug(match ? decodeURIComponent(match[1]) : localStorage.getItem('tenant_slug') || '');
  }, []);

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError('');
    loadConversations()
      .then((page) => {
        if (active && page.data.length > 0) setSelectedId((current) => current ?? page.data[0].id);
      })
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : 'Unable to load chats.');
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [loadConversations]);

  useEffect(() => {
    if (selectedId === null) {
      setActiveConversation(null);
      return;
    }

    let active = true;
    loadConversation(selectedId)
      .catch((reason: unknown) => {
        if (active) setError(reason instanceof Error ? reason.message : 'Unable to load this conversation.');
      });
    return () => {
      active = false;
    };
  }, [loadConversation, selectedId]);

  const realtimeChannels = useMemo(() => {
    const channels: string[] = [];
    if (!isMember && tenantSlug) channels.push(`tenant-support.${tenantSlug}`);
    const conversationIds = new Set(isMember ? conversations.data.map((conversation) => conversation.id) : []);
    if (selectedId !== null) conversationIds.add(selectedId);
    conversationIds.forEach((id) => channels.push(`support-conversations.${id}`));
    return channels;
  }, [conversations.data, isMember, selectedId, tenantSlug]);

  const handleRealtimeMessage = useCallback((event: {conversation_id: number}) => {
    void loadConversations().catch((reason: unknown) => {
      setError(reason instanceof Error ? reason.message : 'Unable to refresh the chat list.');
    });
    if (event.conversation_id === selectedId) {
      void loadConversation(selectedId).catch((reason: unknown) => {
        setError(reason instanceof Error ? reason.message : 'Unable to refresh this conversation.');
      });
    }
  }, [loadConversation, loadConversations, selectedId]);

  const realtimeStatus = useSupportRealtime(realtimeChannels, handleRealtimeMessage, handleTyping);
  const typingEndpoint = selectedId === null
    ? null
    : `${isMember ? API.MemberSupportConversations : API.TenantMemberConversations}/${selectedId}/typing`;
  const [markTyping, stopTyping] = useSupportTyping(typingEndpoint, realtimeStatus === 'connected');

  useEffect(() => {
    messagesEndRef.current?.scrollIntoView({behavior: 'smooth'});
  }, [activeConversation?.messages?.length]);

  async function sendMessage(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const nextFieldErrors: Record<string, string> = {};
    if (composing && isMember) {
      if (!subject.trim()) nextFieldErrors.subject = 'Enter a subject.';
      if (!firstMessage.trim()) nextFieldErrors.firstMessage = 'Enter a message.';
    } else if (!reply.trim()) {
      nextFieldErrors.reply = 'Write a message before sending.';
    }
    setFieldErrors(nextFieldErrors);
    if (Object.keys(nextFieldErrors).length > 0) return;

    stopTyping();
    setError('');
    setSending(true);

    try {
      if (composing && isMember) {
        const {data} = await Axios.post(API.MemberSupportConversations, {
          subject: subject.trim(),
          body: firstMessage.trim(),
        });
        if (!isConversation(data)) throw new Error('The new conversation response was invalid.');
        setSubject('');
        setFirstMessage('');
        setComposing(false);
        setSelectedId(data.id);
        setActiveConversation(data);
        await loadConversations();
        return;
      }

      if (selectedId === null) throw new Error('Select a conversation before sending.');

      const endpoint = isMember
        ? `${API.MemberSupportConversations}/${selectedId}/messages`
        : `${API.TenantMemberConversations}/${selectedId}/messages`;
      const {data} = await Axios.post(endpoint, {body: reply.trim()});
      if (!isConversation(data)) throw new Error('The message response was invalid.');
      setActiveConversation(data);
      setReply('');
      await loadConversations();
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Unable to send this message.');
    } finally {
      setSending(false);
    }
  }

  const statusLabel = {
    disabled: 'Realtime is off — add Pusher keys to enable live updates.',
    connecting: 'Connecting…',
    connected: 'Live',
    disconnected: 'Reconnecting…',
    error: 'Live connection failed. Messages still save normally.',
  }[realtimeStatus];

  return (
    <section className="mx-auto w-full max-w-6xl px-3 py-5 sm:px-5 lg:px-7">
      <header className="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
          <p className="mb-1 text-xs font-bold uppercase tracking-[.15em] text-emerald-600">
            {isMember ? 'Canteen support' : 'Member inbox'}
          </p>
          <h1 className="m-0 text-2xl font-extrabold text-[var(--text-primary)]">
            {isMember ? 'Chat with your canteen admin' : 'Member chats'}
          </h1>
        </div>
        <p className="m-0 text-xs text-[var(--text-secondary)]" role="status">{statusLabel}</p>
      </header>

      {error && <p className="mb-4 rounded-lg bg-rose-100 px-3 py-2 text-sm text-rose-800" role="alert">{error}</p>}

      <div className="grid min-h-[65vh] overflow-hidden rounded-2xl border border-[var(--border)] bg-[var(--surface)] shadow-sm md:grid-cols-[minmax(230px,0.75fr)_minmax(0,1.5fr)]">
        <aside className={`${selectedId !== null || composing ? 'hidden md:flex' : 'flex'} min-w-0 flex-col border-b border-[var(--border)] md:border-b-0 md:border-r`}>
          <div className="flex items-center justify-between gap-2 border-b border-[var(--border)] p-4">
            <h2 className="m-0 text-base font-bold text-[var(--text-primary)]">Conversations</h2>
            {isMember && (
              <button
                type="button"
                onClick={() => {
                  setSelectedId(null);
                  setActiveConversation(null);
                  setComposing(true);
                  setFieldErrors({});
                  setError('');
                }}
                className="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white"
              >
                New chat
              </button>
            )}
          </div>
          <div className="flex-1 space-y-1 overflow-y-auto p-2">
            {loading ? <p className="p-3 text-sm text-[var(--text-secondary)]">Loading chats…</p> : (
              conversations.data.map((conversation) => (
                <button
                  type="button"
                  key={conversation.id}
                  onClick={() => {
                    setComposing(false);
                    setActiveConversation(null);
                    setSelectedId(conversation.id);
                    setFieldErrors({});
                  }}
                  className={`w-full rounded-xl p-3 text-left ${
                    selectedId === conversation.id
                      ? 'bg-emerald-50 ring-1 ring-emerald-200 dark:bg-emerald-950/30'
                      : 'hover:bg-[var(--surface-muted)]'
                  }`}
                >
                  <span className="block truncate text-sm font-bold text-[var(--text-primary)]">{conversation.subject}</span>
                  <span className="mt-1 block text-xs text-[var(--text-secondary)]">
                    {isMember ? 'Canteen admin' : conversation.creator?.name || 'Member'}
                    {' · '}{conversation.messages_count || 0} messages
                  </span>
                  {typingByConversation[conversation.id] && (
                    <TypingIndicator
                      label={isMember ? 'Canteen admin is typing' : 'Member is typing'}
                      className="mt-1 text-xs text-emerald-700"
                    />
                  )}
                </button>
              ))
            )}
            {!loading && conversations.data.length === 0 && (
              <p className="p-3 text-sm text-[var(--text-secondary)]">
                {isMember ? 'Start a chat with your canteen admin.' : 'No member chats yet.'}
              </p>
            )}
          </div>
        </aside>

        <section className={`${selectedId === null && !composing ? 'hidden md:flex' : 'flex'} min-w-0 flex-col`}>
          {composing && isMember ? (
            <form noValidate onSubmit={sendMessage} className="flex flex-1 flex-col">
              <div className="flex items-center gap-3 border-b border-[var(--border)] p-4">
                <button type="button" className="md:hidden" onClick={() => setComposing(false)} aria-label="Back to chats">←</button>
                <h2 className="m-0 text-base font-bold text-[var(--text-primary)]">New chat</h2>
              </div>
              <div className="grid flex-1 content-start gap-3 p-4">
                <label className="grid gap-1 text-sm font-semibold text-[var(--text-primary)]">
                  Subject
                  <input
                    value={subject}
                    onChange={(event) => {
                      setSubject(event.target.value);
                      setFieldErrors((current) => ({...current, subject: ''}));
                    }}
                    aria-invalid={Boolean(fieldErrors.subject)}
                    aria-describedby={fieldErrors.subject ? 'support-subject-error' : undefined}
                    maxLength={255}
                    required
                    className="rounded-xl border border-[var(--border)] bg-[var(--surface-muted)] px-3 py-2 font-normal"
                  />
                  {fieldErrors.subject && <p id="support-subject-error" className="field-error m-0" role="alert">{fieldErrors.subject}</p>}
                </label>
                <label className="grid gap-1 text-sm font-semibold text-[var(--text-primary)]">
                  Message
                  <textarea
                    value={firstMessage}
                    onChange={(event) => {
                      setFirstMessage(event.target.value);
                      setFieldErrors((current) => ({...current, firstMessage: ''}));
                    }}
                    aria-invalid={Boolean(fieldErrors.firstMessage)}
                    aria-describedby={fieldErrors.firstMessage ? 'support-first-message-error' : undefined}
                    maxLength={20000}
                    rows={6}
                    required
                    className="resize-y rounded-xl border border-[var(--border)] bg-[var(--surface-muted)] px-3 py-2 font-normal"
                  />
                  {fieldErrors.firstMessage && <p id="support-first-message-error" className="field-error m-0" role="alert">{fieldErrors.firstMessage}</p>}
                </label>
              </div>
              <div className="border-t border-[var(--border)] p-3 text-right">
                <button type="submit" disabled={sending} className="rounded-xl bg-emerald-600 px-4 py-2 font-bold text-white disabled:opacity-60">
                  {sending ? 'Sending…' : 'Send message'}
                </button>
              </div>
            </form>
          ) : activeConversation ? (
            <>
              <header className="flex items-center gap-3 border-b border-[var(--border)] p-4">
                <button
                  type="button"
                  className="md:hidden"
                  onClick={() => {
                    setActiveConversation(null);
                    setSelectedId(null);
                  }}
                  aria-label="Back to chats"
                >←</button>
                <div className="min-w-0">
                  <h2 className="m-0 truncate text-base font-bold text-[var(--text-primary)]">{activeConversation.subject}</h2>
                  <p className="m-0 text-xs text-[var(--text-secondary)]">
                    {isMember ? 'Canteen admin' : activeConversation.creator?.name || 'Member'}
                  </p>
                  {typingByConversation[activeConversation.id] && (
                    <TypingIndicator
                      label={isMember ? 'Canteen admin is typing' : 'Member is typing'}
                      className="mt-1 text-xs text-emerald-700"
                    />
                  )}
                </div>
              </header>
              <div className="flex-1 space-y-3 overflow-y-auto bg-[var(--surface-muted)] p-4">
                {(activeConversation.messages || []).map((message) => {
                  const mine = isMember ? message.author_role === 'user' : message.author_role === 'admin';
                  return (
                    <div key={message.id} className={`flex ${mine ? 'justify-end' : 'justify-start'}`}>
                      <article className={`max-w-[85%] rounded-2xl px-3 py-2 ${
                        mine ? 'rounded-br-md bg-emerald-600 text-white' : 'rounded-bl-md bg-[var(--surface)] text-[var(--text-primary)] shadow-sm'
                      }`}>
                        <p className="m-0 whitespace-pre-wrap break-words text-sm">{message.body}</p>
                        <time className={`mt-1 block text-right text-[10px] ${mine ? 'text-emerald-100' : 'text-[var(--text-secondary)]'}`}>
                          {new Date(message.created_at).toLocaleString()}
                        </time>
                      </article>
                    </div>
                  );
                })}
                <div ref={messagesEndRef} />
              </div>
              <form noValidate onSubmit={sendMessage} className="flex items-end gap-2 border-t border-[var(--border)] p-3">
                <textarea
                  value={reply}
                  onChange={(event) => {
                    setReply(event.target.value);
                    setError('');
                    setFieldErrors((current) => ({...current, reply: ''}));
                    if (event.target.value.trim()) markTyping();
                    else stopTyping();
                  }}
                  rows={2}
                  maxLength={20000}
                  required
                  aria-label="Write a message"
                  aria-invalid={Boolean(fieldErrors.reply)}
                  aria-describedby={fieldErrors.reply ? 'support-reply-error' : undefined}
                  placeholder="Type a message…"
                  className="min-h-11 min-w-0 flex-1 resize-none rounded-xl border border-[var(--border)] bg-[var(--surface-muted)] px-3 py-2 text-sm text-[var(--text-primary)]"
                />
                <button type="submit" disabled={sending} className="shrink-0 rounded-xl bg-emerald-600 px-4 py-3 text-sm font-bold text-white disabled:opacity-50">
                  {sending ? '…' : 'Send'}
                </button>
              </form>
              {fieldErrors.reply && <p id="support-reply-error" className="field-error mx-3 mb-2" role="alert">{fieldErrors.reply}</p>}
            </>
          ) : (
            <div className="grid flex-1 place-items-center p-6 text-center text-sm text-[var(--text-secondary)]">
              Select a conversation to start messaging.
            </div>
          )}
        </section>
      </div>
    </section>
  );
}
