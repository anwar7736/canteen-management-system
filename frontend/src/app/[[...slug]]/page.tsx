import type { Metadata } from 'next';
import LegacyApp from '../legacy-app';
import MemberLanding from '../../components/auth/MemberLanding';

export async function generateMetadata({
  params,
}: {
  params: Promise<{ slug?: string[] }>;
}): Promise<Metadata> {
  const { slug } = await params;
  if (slug?.[0] === 'admin') {
    return {
      manifest: '/admin/manifest.webmanifest',
      applicationName: 'Smart CanteenAI Admin',
      appleWebApp: {
        capable: true,
        statusBarStyle: 'default',
        title: 'Smart CanteenAI Admin',
      },
    };
  }
  return {};
}

export default async function AppPage({
  params,
}: {
  params: Promise<{ slug?: string[] }>;
}) {
  const { slug } = await params;
  if (!slug?.length) {
    return <MemberLanding />;
  }
  return <LegacyApp />;
}
