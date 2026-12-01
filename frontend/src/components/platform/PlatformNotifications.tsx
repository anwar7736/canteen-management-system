'use client';

import { useEffect, useState } from 'react';
import API from '../../api/API';

type PlatformNotification = {
  id: number;
  notification_id: number;
  status: string;
  create_date: string;
  create_time: string;
  author_name: string;
  msg_title: string;
  msg_body: string;
  tenant_name: string;
};

type NotificationPage = {
  data: PlatformNotification[];
  current_page: number;
  last_page: number;
  total: number;
};

function isNotificationPage(value: unknown): value is NotificationPage {
  if (!value || typeof value !== 'object') return false;
  const page = value as Record<string, unknown>;

  return Array.isArray(page.data)
    && typeof page.current_page === 'number'
    && typeof page.last_page === 'number'
    && typeof page.total === 'number';
}

export default function PlatformNotifications() {
  const [notifications, setNotifications] = useState<NotificationPage>({
    data: [],
    current_page: 1,
    last_page: 1,
    total: 0,
  });
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [updatingId, setUpdatingId] = useState<number | null>(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;

    async function loadNotifications() {
      setLoading(true);
      setError('');
      try {
        const response = await fetch(`${API.PlatformNotifications}?page=${page}`, {
          cache: 'no-store',
          credentials: 'same-origin',
        });
        const result: unknown = await response.json();
        if (!response.ok) {
          const message = result && typeof result === 'object' && 'message' in result
            ? String(result.message)
            : 'Could not load platform notifications.';
          throw new Error(message);
        }
        if (!isNotificationPage(result)) {
          throw new Error('The platform notification response was invalid.');
        }
        if (active) setNotifications(result);
      } catch (reason) {
        if (active) {
          setError(reason instanceof Error ? reason.message : 'Could not load platform notifications.');
        }
      } finally {
        if (active) setLoading(false);
      }
    }

    void loadNotifications();
    return () => {
      active = false;
    };
  }, [page]);

  async function markAsRead(notificationId: number) {
    if (updatingId !== null) return;

    setUpdatingId(notificationId);
    setError('');
    try {
      const response = await fetch(`${API.PlatformNotificationRead}${notificationId}/read`, {
        method: 'POST',
        credentials: 'same-origin',
      });
      const result: unknown = await response.json();
      if (!response.ok) {
        const message = result && typeof result === 'object' && 'message' in result
          ? String(result.message)
          : 'Could not mark this notification as read.';
        throw new Error(message);
      }

      setNotifications((current) => ({
        ...current,
        data: current.data.map((item) => item.notification_id === notificationId
          ? {...item, status: 'Read'}
          : item),
      }));
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Could not mark this notification as read.');
    } finally {
      setUpdatingId(null);
    }
  }

  return (
    <section className="platform-page">
      <div className="platform-hero mb-6">
        <p className="mb-2 text-sm font-bold uppercase tracking-[.15em] text-emerald-100">Canteen messages</p>
        <h1 className="m-0 text-3xl font-extrabold">Notifications</h1>
        <p className="mb-0 mt-2 max-w-2xl text-sm text-emerald-50/85">
          Notices sent by tenant administrators across the platform.
        </p>
      </div>

      {error && <p className="mb-5 rounded-xl bg-red-950 px-4 py-3 text-red-200" role="alert">{error}</p>}

      <section className="platform-panel">
        <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
          <div>
            <h2 className="m-0 text-xl font-extrabold">Inbox</h2>
            <p className="mb-0 mt-1 text-sm text-slate-400">{notifications.total} notification(s)</p>
          </div>
        </div>

        {loading ? (
          <p className="py-6 text-slate-400">Loading notifications…</p>
        ) : notifications.data.length === 0 ? (
          <p className="py-6 text-slate-400">No tenant notifications yet.</p>
        ) : (
          <div className="space-y-3">
            {notifications.data.map((notification) => (
              <article
                key={notification.id}
                className={`rounded-xl border p-4 ${
                  notification.status === 'Read'
                    ? 'border-slate-800 bg-slate-950/30'
                    : 'border-emerald-800/70 bg-emerald-950/20'
                }`}
              >
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="mb-1 text-xs font-bold uppercase tracking-wide text-emerald-300">
                      {notification.tenant_name}
                    </p>
                    <h3 className="m-0 text-base font-bold">{notification.msg_title}</h3>
                  </div>
                  {notification.status !== 'Read' && (
                    <button
                      type="button"
                      onClick={() => void markAsRead(notification.notification_id)}
                      disabled={updatingId !== null}
                      className="rounded-lg border border-slate-700 px-3 py-2 text-xs font-bold disabled:opacity-60"
                    >
                      {updatingId === notification.notification_id ? 'Saving…' : 'Mark read'}
                    </button>
                  )}
                </div>
                <p className="mb-2 mt-3 whitespace-pre-wrap break-words text-sm text-slate-200">{notification.msg_body}</p>
                <p className="m-0 text-xs text-slate-500">
                  From {notification.author_name} · {notification.create_date} {notification.create_time}
                </p>
              </article>
            ))}
          </div>
        )}

        <div className="mt-5 flex items-center justify-between gap-3 text-sm text-slate-500">
          <span>Page {notifications.current_page} of {notifications.last_page}</span>
          <div className="flex gap-2">
            <button
              type="button"
              className="rounded-xl border border-slate-700 px-3 py-2 font-bold disabled:opacity-50"
              onClick={() => setPage((current) => Math.max(1, current - 1))}
              disabled={loading || page <= 1}
            >
              Previous
            </button>
            <button
              type="button"
              className="rounded-xl border border-slate-700 px-3 py-2 font-bold disabled:opacity-50"
              onClick={() => setPage((current) => Math.min(notifications.last_page, current + 1))}
              disabled={loading || page >= notifications.last_page}
            >
              Next
            </button>
          </div>
        </div>
      </section>
    </section>
  );
}
