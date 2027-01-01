import { Metadata } from 'next';
import { notFound, permanentRedirect } from 'next/navigation';
import { UpstreamError } from '@/lib/public-entity';
import { generateMeta, generateCollectionPageSchema, generateBreadcrumbSchema } from '@/lib/seo';
import { publicApi } from '@/lib/api';
import {
  articleApiParams,
  articleListingCanonicalPolicy,
  articleListingUrl,
  firstPageRedirectUrl,
  isOutOfRangePage,
  normalizeArticleSearchParams,
  type RawSearchParams,
} from '@/lib/listing-params';
import ArticleListingClient from './ArticleListingClient';
import './articles.css';

export async function generateMetadata({ searchParams = {} }: { searchParams?: RawSearchParams }): Promise<Metadata> {
  const seoPolicy = articleListingCanonicalPolicy(searchParams);
  return await generateMeta({
    title: 'Bài Viết & Kiến Thức Kính Mắt',
    description: 'Khám phá xu hướng kính mắt mới nhất, mẹo chăm sóc, kiến thức chuyên sâu và đánh giá từ các chuyên gia. Cập nhật liên tục.',
    keywords: 'bài viết kính mắt, kiến thức kính, xu hướng kính, chăm sóc kính, tư vấn kính mắt',
    url: seoPolicy.canonicalUrl,
    robots: seoPolicy.robots,
  });
}

export const revalidate = 60;

export default async function ArticlesPage({ searchParams = {} }: { searchParams?: RawSearchParams }) {
  const filters = normalizeArticleSearchParams(searchParams);
  const seoPolicy = articleListingCanonicalPolicy(searchParams);
  const listingUrl = articleListingUrl(filters);
  const firstPageUrl = firstPageRedirectUrl('/bai-viet', searchParams);
  if (firstPageUrl) permanentRedirect(firstPageUrl);
  const [articleResponse, categoryResponse] = await Promise.all([
    publicApi.getArticles(articleApiParams(filters)).catch(() => null),
    publicApi.getArticleCategories({}).catch(() => []),
  ]);
  if (!articleResponse) throw new UpstreamError('Listing API unavailable for /bai-viet');
  if (isOutOfRangePage(filters.page, articleResponse)) notFound();
  const articles = Array.isArray(articleResponse?.data) ? articleResponse.data : [];
  const categories = Array.isArray(categoryResponse)
    ? categoryResponse.filter((category: any) => category.is_active !== false)
    : [];
  const pagination = {
    currentPage: Number(articleResponse?.current_page) || 1,
    lastPage: Number(articleResponse?.last_page) || 1,
    total: Number(articleResponse?.total) || 0,
  };
  const breadcrumbItems = [
    { name: 'Trang chủ', url: '/' },
    { name: 'Bài viết', url: '/bai-viet' },
  ];

  const collectionSchema = generateCollectionPageSchema({
    name: 'Bài Viết & Kiến Thức Kính Mắt',
    description: 'Khám phá xu hướng kính mắt mới nhất, mẹo chăm sóc và kiến thức chuyên sâu.',
    url: seoPolicy.canonicalUrl,
  });

  return (
    <div style={{ paddingTop: 'var(--header-height)' }}>
      {/* Schema: CollectionPage */}
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(collectionSchema) }}
      />
      {/* Schema: BreadcrumbList */}
      <script
        type="application/ld+json"
        dangerouslySetInnerHTML={{ __html: JSON.stringify(generateBreadcrumbSchema(breadcrumbItems)) }}
      />
      <ArticleListingClient
        key={listingUrl}
        initialArticles={articles}
        initialPagination={pagination}
        initialCategories={categories}
        initialFilters={filters}
      />
    </div>
  );
}
