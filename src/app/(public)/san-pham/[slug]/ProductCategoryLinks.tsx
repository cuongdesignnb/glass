import Link from 'next/link';
import { productCategoryUrl } from '@/lib/listing-params';

type ProductCategory = {
  id?: number | string | null;
  slug?: string | null;
  name?: string | null;
  is_active?: boolean | number | null;
};

type ProductCategoryLinksProps = {
  primaryCategory?: ProductCategory | null;
  categories?: ProductCategory[] | null;
};

function getLinkedCategories(
  primaryCategory: ProductCategory | null | undefined,
  categories: ProductCategory[] | null | undefined,
): ProductCategory[] {
  const primarySlug = typeof primaryCategory?.slug === 'string'
    ? primaryCategory.slug.trim()
    : '';
  const seenIds = new Set<string>();
  const seenSlugs = new Set<string>();

  return (Array.isArray(categories) ? categories : []).filter((category) => {
    const slug = typeof category.slug === 'string' ? category.slug.trim() : '';
    const name = typeof category.name === 'string' ? category.name.trim() : '';

    if (category.is_active === false || !slug || !name || slug === primarySlug) return false;

    const id = category.id === null || category.id === undefined ? '' : String(category.id);
    if (seenSlugs.has(slug) || (id && seenIds.has(id))) return false;

    seenSlugs.add(slug);
    if (id) seenIds.add(id);
    return true;
  });
}

export default function ProductCategoryLinks({ primaryCategory, categories }: ProductCategoryLinksProps) {
  const linkedCategories = getLinkedCategories(primaryCategory, categories);

  return <LinkRow ariaLabel="Danh mục sản phẩm" label="Thuộc danh mục:" items={linkedCategories} href={(category) => productCategoryUrl(category)} />;
}

/** Collections this product belongs to, shown below the buying area. */
export function ProductCollectionLinks({ collections }: { collections?: ProductCategory[] | null }) {
  return <LinkRow ariaLabel="Bộ sưu tập" label="Xem thêm trong bộ sưu tập:" items={getLinkedCategories(null, collections)} href={(collection) => `/bo-suu-tap/${encodeURIComponent(String(collection.slug))}`} />;
}

function LinkRow({ ariaLabel, label, items, href }: {
  ariaLabel: string;
  label: string;
  items: ProductCategory[];
  href: (item: ProductCategory) => string;
}) {
  if (items.length === 0) return null;

  return (
    <nav className="product-category-links" aria-label={ariaLabel}>
      <span className="product-category-links__label">{label}</span>
      <div className="product-category-links__items">
        {items.map((item) => (
          <Link
            key={item.id || item.slug}
            href={href(item)}
            className="product-category-links__item"
          >
            {item.name}
          </Link>
        ))}
      </div>
    </nav>
  );
}
