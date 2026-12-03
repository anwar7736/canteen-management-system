'use client';

import { FormEvent, useEffect, useState } from 'react';
import { Button, Modal } from 'react-bootstrap';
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

type NoticeDraftPreview = {
  draft_id: string;
  title: string;
  body: string;
  tenant_count: number;
  recipient_count: number;
  tenants: Array<{
    id: number;
    name: string;
    slug: string;
    active_admin_count: number;
  }>;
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

function isNoticeDraftPreview(value: unknown): value is NoticeDraftPreview {
  if (!value || typeof value !== 'object') return false;
  const draft = value as Record<string, unknown>;

  return typeof draft.draft_id === 'string'
    && typeof draft.title === 'string'
    && typeof draft.body === 'string'
    && Number.isInteger(draft.tenant_count)
    && Number.isInteger(draft.recipient_count)
    && Array.isArray(draft.tenants)
    && draft.tenants.every((tenant) => (
      Boolean(tenant)
      && typeof tenant === 'object'
      && 'id' in tenant
      && Number.isInteger(tenant.id)
      && 'name' in tenant
      && typeof tenant.name === 'string'
      && 'slug' in tenant
      && typeof tenant.slug === 'string'
      && 'active_admin_count' in tenant
      && Number.isInteger(tenant.active_admin_count)
    ));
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
  const [success, setSuccess] = useState('');
  const [showNoticeModal, setShowNoticeModal] = useState(false);
  const [noticeTitle, setNoticeTitle] = useState('');
  const [noticeBody, setNoticeBody] = useState('');
  const [noticeErrors, setNoticeErrors] = useState<{title?: string; body?: string}>({});
  const [noticeDraft, setNoticeDraft] = useState<NoticeDraftPreview | null>(null);
  const [noticeBusy, setNoticeBusy] = useState(false);
  const [noticeError, setNoticeError] = useState('');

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

  function openNoticeModal() {
    setNoticeTitle('');
    setNoticeBody('');
    setNoticeErrors({});
    setNoticeDraft(null);
    setNoticeError('');
    setSuccess('');
    setShowNoticeModal(true);
  }

  function closeNoticeModal() {
    if (noticeBusy) return;
    setShowNoticeModal(false);
    setNoticeTitle('');
    setNoticeBody('');
    setNoticeErrors({});
    setNoticeDraft(null);
    setNoticeError('');
  }

  async function prepareNotice(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const nextErrors: {title?: string; body?: string} = {};
    if (!noticeTitle.trim()) nextErrors.title = 'Enter a message title.';
    if (!noticeBody.trim()) nextErrors.body = 'Enter a message.';
    setNoticeErrors(nextErrors);
    setNoticeError('');
    if (Object.keys(nextErrors).length > 0) return;

    setNoticeBusy(true);
    try {
      const response = await fetch(API.PlatformAssistantNoticeDraft, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', Accept: 'application/json'},
        credentials: 'same-origin',
        body: JSON.stringify({
          action: 'send_selected_tenant_admin_notice',
          title: noticeTitle.trim(),
          body: noticeBody.trim(),
          all_tenants: true,
        }),
      });
      const result: unknown = await response.json();
      if (!response.ok) {
        const message = result && typeof result === 'object' && 'message' in result
          ? String(result.message)
          : 'Could not prepare this notice.';
        throw new Error(message);
      }
      if (!isNoticeDraftPreview(result)) {
        throw new Error('The notice preview response was invalid.');
      }
      setNoticeDraft(result);
    } catch (reason) {
      setNoticeError(reason instanceof Error ? reason.message : 'Could not prepare this notice.');
    } finally {
      setNoticeBusy(false);
    }
  }

  async function confirmNotice() {
    if (!noticeDraft || noticeBusy) return;

    setNoticeBusy(true);
    setNoticeError('');
    try {
      const response = await fetch(
        `${API.PlatformAssistantNoticeDraft}/${encodeURIComponent(noticeDraft.draft_id)}/confirm`,
        {
          method: 'POST',
          headers: {Accept: 'application/json'},
          credentials: 'same-origin',
        }
      );
      const result: unknown = await response.json();
      if (!response.ok) {
        const message = result && typeof result === 'object' && 'message' in result
          ? String(result.message)
          : 'Could not send this notice.';
        throw new Error(message);
      }
      if (
        !result
        || typeof result !== 'object'
        || !('tenant_count' in result)
        || typeof result.tenant_count !== 'number'
        || !('recipient_count' in result)
        || typeof result.recipient_count !== 'number'
      ) {
        throw new Error('The notice confirmation response was invalid.');
      }
      setSuccess(`Notice sent to ${result.tenant_count} active tenants and ${result.recipient_count} administrators.`);
      setShowNoticeModal(false);
      setNoticeTitle('');
      setNoticeBody('');
      setNoticeErrors({});
      setNoticeDraft(null);
    } catch (reason) {
      setNoticeError(reason instanceof Error ? reason.message : 'Could not send this notice.');
    } finally {
      setNoticeBusy(false);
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
      {success && <p className="mb-5 rounded-xl bg-emerald-950 px-4 py-3 text-emerald-200" role="status">{success}</p>}

      <section className="platform-panel">
        <div className="mb-5 flex flex-wrap items-end justify-between gap-3">
          <div>
            <h2 className="m-0 text-xl font-extrabold">Inbox</h2>
            <p className="mb-0 mt-1 text-sm text-slate-400">{notifications.total} notification(s)</p>
          </div>
          <Button
            variant="success"
            size="sm"
            className="message-send-trigger"
            onClick={openNoticeModal}
            aria-label="Send notice to all active tenant admins"
            title="Send notice to all active tenant admins"
          >
            Send notice
          </Button>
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

      <Modal
        show={showNoticeModal}
        onHide={closeNoticeModal}
        centered
        scrollable
        contentClassName="border border-slate-700 bg-slate-900 text-slate-100"
      >
        <Modal.Header closeButton closeVariant="white" className="border-slate-700 bg-slate-900 text-white">
          <Modal.Title>Send notice to all active tenants</Modal.Title>
        </Modal.Header>
        <Modal.Body className="bg-slate-900 text-slate-100">
          {noticeError && <p className="mb-4 rounded-lg bg-red-950 px-3 py-2 text-sm text-red-200" role="alert">{noticeError}</p>}
          {noticeDraft ? (
            <div className="space-y-4">
              <p className="m-0 text-sm text-slate-300">
                This notice will be sent to <strong>{noticeDraft.tenant_count} active tenant(s)</strong> and{' '}
                <strong>{noticeDraft.recipient_count} active administrator(s)</strong>.
              </p>
              <div className="max-h-40 overflow-y-auto rounded-lg border border-slate-700 bg-slate-950 p-3">
                <ul className="m-0 list-inside list-disc space-y-1 text-sm text-slate-300">
                  {noticeDraft.tenants.map((tenant) => (
                    <li key={tenant.id}>{tenant.name} ({tenant.active_admin_count} admin(s))</li>
                  ))}
                </ul>
              </div>
              <div className="rounded-lg border border-slate-700 p-3">
                <h3 className="mb-1 text-base font-bold">{noticeDraft.title}</h3>
                <p className="m-0 whitespace-pre-wrap break-words text-sm text-slate-300">{noticeDraft.body}</p>
              </div>
              <div className="message-form-actions flex flex-wrap justify-end gap-2">
                <Button variant="outline-secondary" disabled={noticeBusy} onClick={() => setNoticeDraft(null)}>
                  Edit message
                </Button>
                <Button variant="success" disabled={noticeBusy} onClick={() => void confirmNotice()}>
                  {noticeBusy ? 'Sending…' : 'Confirm and send'}
                </Button>
              </div>
            </div>
          ) : (
            <form onSubmit={prepareNotice} className="space-y-4">
              <p className="m-0 text-sm text-slate-400">
                All active tenant administrators will receive this notice. You can review the recipient count before sending.
              </p>
              <div>
                <label htmlFor="platform-notice-title" className="mb-1 block text-sm font-semibold">Title</label>
                <input
                  id="platform-notice-title"
                  value={noticeTitle}
                  onChange={(event) => {
                    setNoticeTitle(event.target.value);
                    setNoticeErrors((current) => ({...current, title: undefined}));
                  }}
                  maxLength={255}
                  className="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-emerald-500"
                  aria-invalid={Boolean(noticeErrors.title)}
                  aria-describedby={noticeErrors.title ? 'platform-notice-title-error' : undefined}
                />
                {noticeErrors.title && <p id="platform-notice-title-error" className="mt-1 text-sm text-red-300" role="alert">{noticeErrors.title}</p>}
              </div>
              <div>
                <label htmlFor="platform-notice-body" className="mb-1 block text-sm font-semibold">Message</label>
                <textarea
                  id="platform-notice-body"
                  value={noticeBody}
                  onChange={(event) => {
                    setNoticeBody(event.target.value);
                    setNoticeErrors((current) => ({...current, body: undefined}));
                  }}
                  maxLength={5000}
                  rows={5}
                  className="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm text-white outline-none focus:border-emerald-500"
                  aria-invalid={Boolean(noticeErrors.body)}
                  aria-describedby={noticeErrors.body ? 'platform-notice-body-error' : undefined}
                />
                {noticeErrors.body && <p id="platform-notice-body-error" className="mt-1 text-sm text-red-300" role="alert">{noticeErrors.body}</p>}
              </div>
              <div className="message-form-actions flex justify-end">
                <Button type="submit" variant="success" disabled={noticeBusy}>
                  {noticeBusy ? 'Preparing…' : 'Review notice'}
                </Button>
              </div>
            </form>
          )}
        </Modal.Body>
        {noticeDraft && (
          <Modal.Footer className="border-slate-700 bg-slate-900">
            <Button variant="outline-secondary" disabled={noticeBusy} onClick={closeNoticeModal}>Cancel</Button>
          </Modal.Footer>
        )}
      </Modal>
    </section>
  );
}
