import { createPanelManifest } from '../../../lib/panel-manifest';
import type { MetadataRoute } from 'next';

export async function GET() {
  const manifest: MetadataRoute.Manifest = createPanelManifest({
    id: '/platform/platform-admin-app',
    name: 'Smart CanteenAI Platform Admin',
    shortName: 'Smart CanteenAI',
    startUrl: '/platform/',
    scope: '/platform/',
    manifestUrl: '/platform/manifest.webmanifest',
    description: 'Smart CanteenAI platform administration panel.',
    themeColor: '#0f172a',
  });

  return new Response(JSON.stringify(manifest), {
    headers: {
      'Cache-Control': 'no-store',
      'Content-Type': 'application/manifest+json; charset=utf-8',
    },
  });
}
