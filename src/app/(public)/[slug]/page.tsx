import { notFound } from 'next/navigation';
import { generateMeta, generateBreadcrumbSchema } from '@/lib/seo';
import { Metadata } from 'next';
import { getPublicSettings } from '@/lib/settings';

export const revalidate = 300;

const API_BASE = process.env.NEXT_PUBLIC_API_URL || 'http://localhost:8000/api';
const INTERNAL_API = process.env.INTERNAL_API_URL || '';
const API_HOST = process.env.API_HOST || '';
const SSR_API = INTERNAL_API || API_BASE;
const APP_URL = process.env.NEXT_PUBLIC_APP_URL || 'http://localhost:3000';

function ssrHeaders(): Record<string, string> {
  const h: Record<string, string> = {};
  if (INTERNAL_API && API_HOST) h['Host'] = API_HOST;
  return h;
}

// The page template already renders the title as the single <h1>, so any <h1>
// typed into the page content is demoted to <h2>.
function demoteH1(html: string): string {
  return html.replace(/<h1(\s|>)/gi, '<h2$1').replace(/<\/h1>/gi, '</h2>');
}

// Meta description fallback taken from the page's own text (not the title).
function excerpt(html: string, max = 155): string {
  const text = html
    .replace(/<(script|style)[^>]*>[\s\S]*?<\/>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&amp;/gi, '&')
    .replace(/\s+/g, ' ')
    .trim();
  if (text.length <= max) return text;
  const cut = text.slice(0, max);
  return cut.slice(0, Math.max(cut.lastIndexOf(' '), 60)).replace(/[,;:\-–]+$/, '') + '…';
}

function pageDescription(page: any, siteName: string): string {
  return page.meta_desc || (page.content ? excerpt(page.content) : '') || `${page.title} - ${siteName}`;
}

async function getPage(slug: string) {
  try {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);
    const res = await fetch(`${SSR_API}/public/pages/${slug}`, {
      headers: ssrHeaders(),
      signal: controller.signal,
    });
    clearTimeout(timeout);
    if (!res.ok) return null;
    return res.json();
  } catch {
    return null;
  }
}

export async function generateMetadata({ params }: { params: Promise<{ slug: string }> }): Promise<Metadata> {
  const { slug } = await params;
  const page = await getPage(slug);
  if (!page) return {};
  const settings = await getPublicSettings();
  const siteName = settings['site_name'] || 'MITOO';
  return await generateMeta({
    title: page.meta_title || page.title,
    description: pageDescription(page, siteName),
    url: `/${page.slug}`,
  });
}

export default async function StaticPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  const page = await getPage(slug);
  if (!page) return notFound();

  const settings = await getPublicSettings();
  const siteName = settings['site_name'] || 'MITOO';

  const breadcrumbItems = [
    { name: 'Trang chủ', url: '/' },
    { name: page.title, url: `/${page.slug}` },
  ];

  // WebPage Schema
  const webPageSchema = {
    '@context': 'https://schema.org',
    '@type': 'WebPage',
    name: page.title,
    description: pageDescription(page, siteName),
    url: `${APP_URL}/${page.slug}`,
    isPartOf: {
      '@type': 'WebSite',
      name: siteName,
      url: APP_URL,
    },
    dateModified: page.updated_at,
  };

  return (
    <div style={{ paddingTop: 'var(--header-height)' }}>
      {/* Schema: WebPage */}
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(webPageSchema) }}
      />
      {/* Schema: BreadcrumbList */}
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(generateBreadcrumbSchema(breadcrumbItems)) }}
      />

      <div className="container" style={{ paddingTop: '40px', paddingBottom: '60px', minHeight: '60vh' }}>
        <header style={{ marginBottom: '40px', borderBottom: '1px solid var(--color-gray-200)', paddingBottom: '20px' }}>
          <h1 style={{ fontSize: '2.5rem', fontFamily: 'var(--font-display)', color: 'var(--color-text-heading)' }}>
            {page.title}
          </h1>
        </header>

        {page.content ? (
          <div
            className="article-content"
            dangerouslySetInnerHTML={{ __html: demoteH1(page.content) }}
            style={{
              color: 'var(--color-text)',
              lineHeight: 1.8,
              fontSize: '1.05rem',
            }}
          />
        ) : (
          <div style={{ textAlign: 'center', padding: '40px 0', opacity: 0.5 }}>
            <p>Noi dung dang duoc cap nhat...</p>
          </div>
        )}
      </div>
    </div>
  );
}
