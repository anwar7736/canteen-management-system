import type { Metadata } from 'next';

export const metadata: Metadata = {
  manifest: '/admin/manifest.webmanifest',
  applicationName: 'Smart CanteenAI Admin',
  appleWebApp: {
    capable: true,
    statusBarStyle: 'default',
    title: 'Smart CanteenAI Admin',
  },
};

export default function AdminLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return children;
}
