'use client';

import { useEffect, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faBell, faBellSlash } from '@fortawesome/free-solid-svg-icons';
import { useSession } from 'next-auth/react';

type Panel = 'member' | 'admin' | 'platform';

type Props = {
  panel: Panel;
};

function apiPath(panel: Panel): string {
  if (panel === 'platform') return '/api/backend/platform/push/subscription';
  if (panel === 'admin') return '/api/backend/tenant/push/subscription';
  return '/api/backend/push/subscription';
}

async function requestJson(
  path: string,
  method: string,
  body?: object,
  sessionTenantSlug?: string
) {
  const tenantMatch = window.location.pathname.match(/^\/t\/([^/]+)/);
  const tenantSlug = tenantMatch
    ? decodeURIComponent(tenantMatch[1])
    : sessionTenantSlug || window.localStorage.getItem('tenant_slug');
  const tenantHeader = tenantSlug ? { 'X-Tenant-Slug': tenantSlug } : undefined;
  const response = await fetch(path, {
    method,
    credentials: 'same-origin',
    headers: body
      ? { 'Content-Type': 'application/json', ...tenantHeader }
      : tenantHeader,
    body: body ? JSON.stringify(body) : undefined,
    cache: 'no-store',
  });
  const result = await response.json().catch(() => ({}));

  if (!response.ok) {
    throw new Error(
      typeof result.message === 'string' ? result.message : 'Could not update browser notification settings.'
    );
  }

  return result;
}

function decodeVapidKey(value: string): ArrayBuffer {
  const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
  const decoded = window.atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '='));
  const buffer = new ArrayBuffer(decoded.length);
  const key = new Uint8Array(buffer);

  for (let index = 0; index < decoded.length; index += 1) {
    key[index] = decoded.charCodeAt(index);
  }

  return buffer;
}

export default function BrowserPushToggle({ panel }: Props) {
  const { data: session, status: sessionStatus } = useSession();
  const [enabled, setEnabled] = useState(false);
  const [supported, setSupported] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [vapidPublicKey, setVapidPublicKey] = useState('');
  const basePath = apiPath(panel);
  const sessionTenantSlug = panel === 'platform' ? undefined : session?.user?.tenantSlug;

  useEffect(() => {
    let active = true;
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
      setSupported(false);
      return () => {
        active = false;
      };
    }
    if (sessionStatus === 'loading') {
      return () => {
        active = false;
      };
    }

    const loadStatus = async () => {
      setError('');
      const keyResponse = await requestJson(
        '/api/backend/push/vapid-public-key',
        'GET',
        undefined,
        sessionTenantSlug
      );
      if (typeof keyResponse.publicKey !== 'string' || !keyResponse.publicKey) {
        throw new Error('Browser notifications are not configured on the server.');
      }
      if (active) setVapidPublicKey(keyResponse.publicKey);

      const registration = await navigator.serviceWorker.getRegistration();
      const subscription = await registration?.pushManager.getSubscription();
      if (!subscription) return;

      const result = await requestJson(
        `${basePath}/status`,
        'POST',
        { endpoint: subscription.endpoint },
        sessionTenantSlug
      );
      if (active) setEnabled(result.enabled === true);
    };

    loadStatus().catch((loadError: unknown) => {
      if (active) {
        setError(loadError instanceof Error ? loadError.message : 'Could not load browser notification settings.');
      }
    });

    return () => {
      active = false;
    };
  }, [basePath, sessionStatus, sessionTenantSlug]);

  async function toggleNotifications() {
    setBusy(true);
    setError('');

    try {
      if (!window.isSecureContext) {
        throw new Error('Browser notifications require a secure HTTPS connection.');
      }

      if (enabled) {
        const registration = await navigator.serviceWorker.getRegistration();
        const existingSubscription = await registration?.pushManager.getSubscription();
        if (existingSubscription) {
          await requestJson(
            basePath,
            'DELETE',
            { endpoint: existingSubscription.endpoint },
            sessionTenantSlug
          );
          await existingSubscription.unsubscribe();
        }
        setEnabled(false);
        return;
      }

      if (!vapidPublicKey) {
        throw new Error('Browser notifications are not configured on the server.');
      }

      if (Notification.permission === 'denied') {
        throw new Error('Browser notifications are blocked. Allow them in your browser site settings.');
      }

      const permissionRequest = Notification.permission === 'granted'
        ? Promise.resolve<NotificationPermission>('granted')
        : Notification.requestPermission();
      const permission = await permissionRequest;
      if (permission !== 'granted') {
        throw new Error('Allow browser notifications to enable alerts.');
      }

      const registration = await navigator.serviceWorker.register('/sw.js');
      const existingSubscription = await registration.pushManager.getSubscription();
      const subscription = existingSubscription || await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: decodeVapidKey(vapidPublicKey),
      });
      const json = subscription.toJSON();
      if (!json.endpoint || !json.keys?.p256dh || !json.keys.auth) {
        throw new Error('The browser returned an incomplete notification subscription.');
      }

      await requestJson(
        basePath,
        'POST',
        {
          endpoint: json.endpoint,
          keys: json.keys,
          contentEncoding: 'aes128gcm',
        },
        sessionTenantSlug
      );
      setEnabled(true);
    } catch (toggleError: unknown) {
      setError(toggleError instanceof Error ? toggleError.message : 'Could not update browser notification settings.');
    } finally {
      setBusy(false);
    }
  }

  if (!supported) {
    return (
      <span className="text-xs text-slate-500" title="This browser does not support push notifications.">
        Alerts unavailable
      </span>
    );
  }

  return (
    <div className="browser-push-toggle">
      <button
        type="button"
        onClick={toggleNotifications}
        disabled={busy || (!enabled && !vapidPublicKey)}
        aria-pressed={enabled}
        aria-label={error ? `Alerts unavailable: ${error}` : busy ? 'Updating alerts' : enabled ? 'Disable alerts' : 'Enable alerts'}
        title={error || (busy ? 'Updating alerts' : enabled ? 'Disable alerts' : 'Enable alerts')}
        className="inline-flex items-center gap-2 rounded-xl border border-[var(--border)] bg-[var(--surface)] px-3 py-2 text-xs font-semibold text-[var(--text-primary)] disabled:cursor-wait disabled:opacity-60"
      >
        <FontAwesomeIcon icon={enabled ? faBellSlash : faBell} aria-hidden="true" />
        <span className="browser-push-toggle-label">{busy ? 'Updating…' : enabled ? 'Disable alerts' : 'Enable alerts'}</span>
        {error && <span className="browser-push-toggle-warning" aria-hidden="true">!</span>}
      </button>
      {error && <span role="alert" className="text-xs text-rose-600">{error}</span>}
    </div>
  );
}
