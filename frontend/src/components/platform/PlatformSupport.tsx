'use client';

import { FormEvent, useCallback, useEffect, useMemo, useState } from 'react';
import TypingIndicator from '../TypingIndicator';
import { useSupportRealtime, useSupportTyping, useSupportTypingIndicators } from '../../lib/support-realtime';

type SupportMessage = {
  id: number;
  author_role: string;
  body: string;
  created_at: string;
  author: { name: string; username: string } | null;
};

type SupportConversation = {
  id: number;
  subject: string;
  status: string;
  messages_count?: number;
  messages?: SupportMessage[];
  tenant?: { name: string; slug: string } | null;
  creator?: { name: string; username: string } | null;
};

type ConversationPage = {
  data: SupportConversation[];
  current_page: number;
  last_page: number;
  total: number;
};

async function readJson(response: Response): Promise<unknown> {
  const result: unknown = await response.json();
  if (!response.ok) {
    const message = result && typeof result === 'object' && 'message' in result
      ? String(result.message)
      : 'The support request failed.';
    throw new Error(message);
  }
  return result;
}

function isConversationPage(value: unknown): value is ConversationPage {
  if (!value || typeof value !== 'object') return false;
  const page = value as Record<string, unknown>;
  return Array.isArray(page.data)
    && typeof page.current_page === 'number'
    && typeof page.last_page === 'number'
    && typeof page.total === 'number';
}

export default function PlatformSupport() {
  const [conversations, setConversations] = useState<ConversationPage>({
    data: [],
    current_page: 1,
    last_page: 1,
    total: 0,
  });
  const [page, setPage] = useState(1);
  const [refreshKey, setRefreshKey] = useState(0);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [activeConversation, setActiveConversation] = useState<SupportConversation | null>(null);
  const [reply, setReply] = useState('');
  const [loadingList, setLoadingList] = useState(true);
  const [loadingConversation, setLoadingConversation] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const [replyError, setReplyError] = useState('');
  const {typingByConversation, handleTyping} = useSupportTypingIndicators('platform_admin');

  const loadConversation = useCallback(async (conversationId: number) => {
    const result = await readJson(await fetch(
      `/api/backend/platform/support/conversations/${conversationId}`,
      {cache: 'no-store'}
    ));
    if (!result || typeof result !== 'object' || !('messages' in result) || !Array.isArray(result.messages)) {
      throw new Error('The support conversation response was invalid.');
    }
    setActiveConversation(result as SupportConversation);
  }, []);

  useEffect(() => {
    let active = true;
    setLoadingList(true);
    setError('');
    fetch(`/api/backend/platform/support/conversations?page=${page}`, { cache: 'no-store' })
      .then(readJson)
      .then((result) => {
        if (!isConversationPage(result)) throw new Error('The support inbox response was invalid.');
        if (active) setConversations(result);
      })
      .catch((reason) => {
        if (active) setError(reason instanceof Error ? reason.message : 'Unable to load support messages.');
      })
      .finally(() => {
        if (active) setLoadingList(false);
      });
    return () => {
      active = false;
    };
  }, [page, refreshKey]);

  useEffect(() => {
    if (selectedId === null) {
      setActiveConversation(null);
      return;
    }

    let active = true;
    setLoadingConversation(true);
    fetch(`/api/backend/platform/support/conversations/${selectedId}`, { cache: 'no-store' })
      .then(readJson)
      .then((result) => {
        if (!result || typeof result !== 'object' || !('messages' in result) || !Array.isArray(result.messages)) {
          throw new Error('The support conversation response was invalid.');
        }
        if (active) setActiveConversation(result as SupportConversation);
      })
      .catch((reason) => {
        if (active) setError(reason instanceof Error ? reason.message : 'Unable to load this conversation.');
      })
      .finally(() => {
        if (active) setLoadingConversation(false);
      });
    return () => {
      active = false;
    };
  }, [selectedId]);

  const realtimeChannels = useMemo(() => [
    'platform-support',
    ...(selectedId === null ? [] : [`support-conversations.${selectedId}`]),
  ], [selectedId]);
  const handleRealtimeMessage = useCallback((event: {conversation_id: number}) => {
    setRefreshKey((current) => current + 1);
    if (event.conversation_id === selectedId) {
      void loadConversation(selectedId).catch((reason: unknown) => {
        setError(reason instanceof Error ? reason.message : 'Unable to refresh this conversation.');
      });
    }
  }, [loadConversation, selectedId]);
  const realtimeStatus = useSupportRealtime(realtimeChannels, handleRealtimeMessage, handleTyping);
  const typingEndpoint = selectedId === null
    ? null
    : `/api/backend/platform/support/conversations/${selectedId}/typing`;
  const [markTyping, stopTyping] = useSupportTyping(typingEndpoint, realtimeStatus === 'connected');

  async function sendReply(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (selectedId === null) return;
    if (!reply.trim()) {
      setReplyError('Enter a reply before sending.');
      return;
    }

    stopTyping();
    setSending(true);
    setError('');
    setReplyError('');
    try {
      const response = await fetch(`/api/backend/platform/support/conversations/${selectedId}/messages`, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', Accept: 'application/json'},
        body: JSON.stringify({body: reply.trim()}),
      });
      const result = await readJson(response);
      if (!result || typeof result !== 'object' || !('messages' in result) || !Array.isArray(result.messages)) {
        throw new Error('The support reply response was invalid.');
      }
      setActiveConversation(result as SupportConversation);
      setReply('');
      setRefreshKey((current) => current + 1);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Unable to send your reply.');
    } finally {
      setSending(false);
    }
  }

  return (
    <section className="platform-page">
      <div>
        <div className="platform-hero mb-6">
          <p className="mb-2 text-sm font-bold uppercase tracking-[.15em] text-emerald-100">Support</p>
          <h1 className="m-0 text-3xl font-extrabold">Platform support inbox</h1>
          <p className="mb-0 mt-2 text-sm text-emerald-50/85">
            Read canteen admin requests and reply in the conversation thread.
          </p>
          <p className="mb-0 mt-2 text-xs text-emerald-100" role="status">
            {realtimeStatus === 'connected'
              ? 'Live updates connected'
              : realtimeStatus === 'disabled'
                ? 'Add Pusher keys to enable live updates'
                : realtimeStatus === 'error'
                  ? 'Live connection failed; messages remain available'
                  : 'Connecting to live updates…'}
          </p>
        </div>

        {error && <p className="mb-5 rounded-xl bg-red-950 px-4 py-3 text-red-200" role="alert">{error}</p>}

        <div className="grid gap-5 lg:grid-cols-[minmax(280px,0.8fr)_minmax(0,1.7fr)]">
          <section className="platform-panel">
            <div className="mb-4 flex items-center justify-between gap-3">
              <h2 className="m-0 text-lg font-extrabold">Canteen messages</h2>
              <span className="text-sm text-slate-400">{conversations.total} total</span>
            </div>
            {loadingList ? <p className="py-5 text-slate-400">Loading messages…</p> : (
              <div className="flex flex-col gap-2">
                {conversations.data.map((conversation) => (
                  <button
                    type="button"
                    key={conversation.id}
                    onClick={() => {
                      setSelectedId(conversation.id);
                      setReplyError('');
                      setReply('');
                    }}
                    className={`rounded-xl border p-3 text-left transition ${
                      selectedId === conversation.id
                        ? 'border-emerald-500 bg-emerald-950/50'
                        : 'border-slate-700 hover:border-slate-500'
                    }`}
                  >
                    <span className="block font-bold text-slate-100">{conversation.subject}</span>
                    <span className="mt-1 block text-sm text-slate-400">
                      {conversation.tenant?.name || 'Unknown canteen'} · {conversation.messages_count || 0} message(s)
                    </span>
                    {typingByConversation[conversation.id] && (
                      <TypingIndicator
                        label="Canteen admin is typing"
                        className="mt-1 text-xs text-emerald-300"
                      />
                    )}
                    <span className="mt-1 block text-xs uppercase text-emerald-300">{conversation.status}</span>
                  </button>
                ))}
                {!conversations.data.length && <p className="py-4 text-slate-400">No support requests yet.</p>}
              </div>
            )}
            <div className="mt-5 flex items-center justify-between gap-3 text-sm text-slate-400">
              <button
                type="button"
                className="rounded-lg border border-slate-700 px-3 py-2 disabled:opacity-50"
                disabled={loadingList || page <= 1}
                onClick={() => setPage((current) => Math.max(1, current - 1))}
              >
                Previous
              </button>
              <span>Page {conversations.current_page} of {conversations.last_page}</span>
              <button
                type="button"
                className="rounded-lg border border-slate-700 px-3 py-2 disabled:opacity-50"
                disabled={loadingList || page >= conversations.last_page}
                onClick={() => setPage((current) => Math.min(conversations.last_page, current + 1))}
              >
                Next
              </button>
            </div>
          </section>

          <section className="platform-panel">
            {loadingConversation ? <p className="py-6 text-slate-400">Loading conversation…</p> : activeConversation ? (
              <>
                <header className="mb-4 border-b border-slate-700 pb-4">
                  <p className="mb-1 text-sm text-emerald-300">{activeConversation.tenant?.name || 'Unknown canteen'}</p>
                  <h2 className="m-0 text-xl font-extrabold">{activeConversation.subject}</h2>
                  <p className="mb-0 mt-1 text-sm text-slate-400">
                    Started by {activeConversation.creator?.name || 'Deleted account'} · {activeConversation.status}
                  </p>
                  {typingByConversation[activeConversation.id] && (
                    <TypingIndicator
                      label="Canteen admin is typing"
                      className="mt-1 text-xs text-emerald-300"
                    />
                  )}
                </header>
                <div className="flex max-h-[55vh] flex-col gap-3 overflow-y-auto">
                  {(activeConversation.messages || []).map((message) => (
                    <article key={message.id} className="rounded-xl border border-slate-700 bg-slate-900/60 p-4">
                      <div className="mb-2 flex flex-wrap justify-between gap-2">
                        <strong className="text-slate-100">
                          {message.author_role === 'platform_admin' ? 'Platform support' : 'Canteen admin'}
                        </strong>
                        <time className="text-xs text-slate-400">{new Date(message.created_at).toLocaleString()}</time>
                      </div>
                      <p className="mb-0 whitespace-pre-wrap text-slate-300">{message.body}</p>
                    </article>
                  ))}
                </div>
                <form noValidate onSubmit={sendReply} className="mt-5 border-t border-slate-700 pt-4">
                  <label htmlFor="platform-support-reply" className="mb-2 block text-sm font-bold text-slate-300">Reply</label>
                  <textarea
                    id="platform-support-reply"
                    className="platform-filter min-h-28 w-full"
                    maxLength={20000}
                    value={reply}
                    onChange={(event) => {
                      setReply(event.target.value);
                      setError('');
                      setReplyError('');
                      if (event.target.value.trim()) markTyping();
                      else stopTyping();
                    }}
                    aria-invalid={Boolean(replyError)}
                    aria-describedby={replyError ? 'platform-support-reply-error' : undefined}
                    required
                  />
                  {replyError && <p id="platform-support-reply-error" className="field-error" role="alert">{replyError}</p>}
                  <button type="submit" className="mt-3 rounded-xl bg-emerald-600 px-4 py-2 font-bold text-white disabled:opacity-50" disabled={sending}>
                    {sending ? 'Sending…' : 'Send reply'}
                  </button>
                </form>
              </>
            ) : (
              <div className="grid min-h-64 place-items-center text-center text-slate-400">
                Select a canteen support conversation to read and reply.
              </div>
            )}
          </section>
        </div>
      </div>
    </section>
  );
}
