import type { Metadata } from 'next';

export const metadata: Metadata = {
  manifest: '/platform/manifest.webmanifest',
  applicationName: 'Smart CanteenAI Platform Admin',
  appleWebApp: {
    capable: true,
    statusBarStyle: 'default',
    title: 'Smart CanteenAI Platform Admin',
  },
};

export default function PlatformLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return children;
}
