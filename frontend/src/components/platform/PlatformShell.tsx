'use client';

import { useEffect, useState, type ReactNode } from 'react';
import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { signOut } from 'next-auth/react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
  faBars,
  faBell,
  faBuilding,
  faCreditCard,
  faLifeRing,
  faHouse,
  faLayerGroup,
  faPowerOff,
  faSliders,
} from '@fortawesome/free-solid-svg-icons';
import { rememberSidebarScroll, restoreSidebarScroll } from '../../utils/sidebarScroll';
import BrowserPushToggle from '../BrowserPushToggle';
import AssistantWidget from '../AssistantWidget';

const navigation = [
  { href: '/platform', label: 'Overview', icon: faHouse },
  { href: '/platform/tenants', label: 'Tenants', icon: faBuilding },
  { href: '/platform/plans', label: 'Plans', icon: faLayerGroup },
  { href: '/platform/payments', label: 'Payments', icon: faCreditCard },
  { href: '/platform/notifications', label: 'Notifications', icon: faBell },
  { href: '/platform/support', label: 'Support inbox', icon: faLifeRing },
  { href: '/platform/settings', label: 'Settings', icon: faSliders },
];

export default function PlatformShell({ children }: { children: ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [signingOut, setSigningOut] = useState(false);

  useEffect(() => {
    restoreSidebarScroll();
  }, [pathname]);

  function isActive(href: string) {
    if (href !== '/platform') return pathname === href || pathname.startsWith(`${href}/`);
    return pathname === href;
  }

  async function handleSignOut() {
    if (signingOut) return;
    setSigningOut(true);
    try {
      await signOut({ redirect: false });
      router.replace('/platform/login');
    } catch (error) {
      console.error('Unable to sign out:', error);
      setSigningOut(false);
    }
  }

  return (
    <>
      <aside className={`admin-sidebar ${sidebarOpen ? 'is-open' : ''}`} aria-label="Platform navigation">
        <div className="brand-lockup">
          <div className="brand-mark" aria-hidden="true">C</div>
          <div className="min-w-0">
            <div className="brand-title">CanteenOS</div>
            <div className="brand-subtitle">Platform administration</div>
          </div>
        </div>
        <div className="sidebar-section-label">Platform</div>
        <nav className="sidebar-nav">
          {navigation.map(({ href, label, icon }) => (
            <Link
              key={href}
              href={href}
              scroll={href.includes('#') ? undefined : false}
              className={`sidebar-link ${isActive(href) ? 'active' : ''}`}
              aria-current={isActive(href) ? 'page' : undefined}
              onClick={() => {
                rememberSidebarScroll(new URL(href, window.location.origin).pathname);
                setSidebarOpen(false);
              }}
            >
              <FontAwesomeIcon icon={icon} aria-hidden="true" />
              <span>{label}</span>
            </Link>
          ))}
        </nav>
        <div className="sidebar-footer">
          <div className="font-semibold text-slate-200">Platform admin</div>
          <div className="mt-1">All tenant workspaces</div>
        </div>
      </aside>

      <button
        type="button"
        className={`admin-sidebar-backdrop ${sidebarOpen ? 'is-open' : ''}`}
        onClick={() => setSidebarOpen(false)}
        aria-label="Close platform navigation"
      />

      <header className="admin-topbar">
        <button
          type="button"
          className="admin-sidebar-toggle"
          onClick={() => setSidebarOpen((current) => !current)}
          aria-label="Open platform navigation"
        >
          <FontAwesomeIcon icon={faBars} aria-hidden="true" />
        </button>
        <div className="min-w-0">
          <div className="topbar-shop">Platform administration</div>
          <div className="topbar-caption truncate">CanteenOS control plane</div>
        </div>
        <BrowserPushToggle panel="platform" />
        <button
          type="button"
          className="platform-signout ml-auto disabled:opacity-60"
          onClick={handleSignOut}
          disabled={signingOut}
          aria-label={signingOut ? 'Signing out' : 'Sign out'}
        >
          <FontAwesomeIcon icon={faPowerOff} aria-hidden="true" />
          <span>{signingOut ? 'Signing out…' : 'Sign out'}</span>
        </button>
      </header>

      <main className="admin-app-main">{children}</main>
      <AssistantWidget panel="platform-admin"/>
    </>
  );
}
