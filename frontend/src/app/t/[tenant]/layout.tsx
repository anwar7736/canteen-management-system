import type { Metadata } from 'next';

export async function generateMetadata({
  params,
}: {
  params: Promise<{ tenant: string }>;
}): Promise<Metadata> {
  const { tenant } = await params;

  return {
    manifest: '/manifest.json',
    applicationName: 'Smart CanteenAI',
    appleWebApp: {
      capable: true,
      statusBarStyle: 'default',
      title: 'Smart CanteenAI',
    },
  };
}

export default function TenantLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return children;
}
