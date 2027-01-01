"use client";

import { useState, useCallback, useEffect, useRef, useMemo } from "react";
import { publicApi } from "@/lib/api";
import { formatPrice, COLORS } from "@/lib/constants";
import { productCategoryUrl } from "@/lib/listing-params";
import Link from "next/link";
import Image from "next/image";
import dynamic from "next/dynamic";
import {
  FiStar,
  FiShoppingBag,
  FiHeart,
  FiShare2,
  FiChevronLeft,
  FiChevronRight,
  FiCheck,
  FiCamera,
  FiX,
  FiCheckCircle,
  FiTruck,
  FiRefreshCw,
  FiShield,
  FiArrowRight,
} from "react-icons/fi";
import { RiGlassesLine } from "react-icons/ri";
import { useCart } from "@/lib/useCart";
import "./product-detail.css";

const TryOnModal = dynamic(
  () => import("@/components/layout/TryOnModal"),
  { ssr: false, loading: () => null },
);

interface ProductDetailClientProps {
  product: any;
  reviewData: any;
  apiMediaUrl: string;
}

function StarRatingInput({
  value,
  onChange,
}: {
  value: number;
  onChange: (v: number) => void;
}) {
  const [hover, setHover] = useState(0);
  return (
    <div className="star-rating-input">
      {[1, 2, 3, 4, 5].map((star) => (
        <button
          key={star}
          type="button"
          onMouseEnter={() => setHover(star)}
          onMouseLeave={() => setHover(0)}
          onClick={() => onChange(star)}
          className={`star-btn ${star <= (hover || value) ? "star-btn--active" : ""}`}
        >
          <FiStar />
        </button>
      ))}
    </div>
  );
}

function StarDisplay({ rating, size = 14 }: { rating: number; size?: number }) {
  return (
    <div style={{ display: "flex", gap: "2px" }}>
      {[1, 2, 3, 4, 5].map((star) => (
        <FiStar
          key={star}
          style={{
            fontSize: `${size}px`,
            color: star <= rating ? "#f59e0b" : "rgba(255,255,255,0.15)",
            fill: star <= rating ? "#f59e0b" : "none",
          }}
        />
      ))}
    </div>
  );
}

export default function ProductDetailClient({
  product,
  reviewData,
  apiMediaUrl,
}: ProductDetailClientProps) {
  const { addItem } = useCart();
  const [selectedColor, setSelectedColor] = useState<string>(
    product.colors?.[0] || "",
  );
  const [selectedColorName, setSelectedColorName] = useState<string>(
    product.color_names?.[0] || "",
  );
  const [quantity, setQuantity] = useState(1);
  const [activeTab, setActiveTab] = useState<
    "description" | "specs" | "reviews" | "faq"
  >("description");
  const [mainImageIndex, setMainImageIndex] = useState(0);

  // Review form
  const [showReviewForm, setShowReviewForm] = useState(false);
  const [reviewForm, setReviewForm] = useState({
    customer_name: "",
    customer_phone: "",
    rating: 5,
    comment: "",
  });
  const [reviewImages, setReviewImages] = useState<File[]>([]);
  const [submitting, setSubmitting] = useState(false);
  const [submitted, setSubmitted] = useState(false);
  const [showTryOn, setShowTryOn] = useState(false);
  const [selectedAddons, setSelectedAddons] = useState<
    Record<number, number | null>
  >({});

  // A ref to prevent the URL-updating effect from running before the initial URL params have been parsed and loaded.
  const isInitializedRef = useRef(false);

  // Parse URL parameters on mount
  useEffect(() => {
    if (typeof window !== "undefined" && !isInitializedRef.current) {
      const params = new URLSearchParams(window.location.search);
      // Old indexed URLs can carry line breaks/double spaces in the colour name.
      const colorParam = params.get("color")?.replace(/\s+/g, " ").trim();
      const optionIdsParam = params.get("option_ids");

      let index = -1;
      if (colorParam) {
        if (product.color_names) {
          index = product.color_names.findIndex(
            (c: string) => c && c.toLowerCase() === colorParam.toLowerCase()
          );
        }
        if (index === -1 && product.colors) {
          index = product.colors.findIndex(
            (c: string) => c && c.toLowerCase() === colorParam.toLowerCase()
          );
        }
        if (index !== -1) {
          setSelectedColor(product.colors?.[index] || "");
          setSelectedColorName(product.color_names?.[index] || "");
          setMainImageIndex(0);
        }
      }

      if (optionIdsParam) {
        const optionIds = optionIdsParam.split(",").map((id) => parseInt(id, 10)).filter(Boolean);
        const newAddons: Record<number, number> = {};
        if (product.addon_groups) {
          product.addon_groups.forEach((group: any) => {
            const foundOpt = (group.options || []).find((opt: any) =>
              optionIds.includes(opt.id)
            );
            if (foundOpt) {
              newAddons[group.id] = foundOpt.id;
            }
          });
          setSelectedAddons(newAddons);
        }
      }
      isInitializedRef.current = true;
    }
  }, [product]);

  // Synchronize state back to the URL search params, but ONLY after initialization is complete
  useEffect(() => {
    if (typeof window !== "undefined" && isInitializedRef.current) {
      const params = new URLSearchParams(window.location.search);
      if (selectedColorName) {
        params.set("color", selectedColorName);
      } else if (selectedColor) {
        params.set("color", selectedColor);
      } else {
        params.delete("color");
      }

      const activeOptionIds: number[] = [];
      Object.values(selectedAddons).forEach((val) => {
        if (val) activeOptionIds.push(val);
      });

      if (activeOptionIds.length > 0) {
        params.set("option_ids", activeOptionIds.join(","));
      } else {
        params.delete("option_ids");
      }

      const newSearch = params.toString();
      const newUrl = window.location.pathname + (newSearch ? `?${newSearch}` : "");
      window.history.replaceState(null, "", newUrl);
    }
  }, [selectedColor, selectedColorName, selectedAddons]);

  // Calculate total additional price for selected addons
  const addonTotal = useMemo(() => {
    let total = 0;
    if (product.addon_groups && product.addon_prices) {
      const priceMap: Record<number, number> = {};
      (product.addon_prices || []).forEach((p: any) => {
        priceMap[p.option_id] = Number(p.additional_price) || 0;
      });

      product.addon_groups.forEach((group: any) => {
        const selectedOptionId = selectedAddons[group.id];
        if (selectedOptionId) {
          const opt = (group.options || []).find(
            (o: any) => o.id === selectedOptionId,
          );
          if (opt) {
            total += priceMap[opt.id] || 0;
          }
        }
      });
    }
    return total;
  }, [selectedAddons, product]);

  const currentBasePrice = Number(product.price) + addonTotal;
  const currentSalePrice = product.sale_price ? Number(product.sale_price) + addonTotal : null;

  // Reviews pagination (client-side load more)
  const [reviews, setReviews] = useState(reviewData?.reviews?.data || []);
  const stats = reviewData?.stats || {
    count: 0,
    average: 0,
    distribution: { 5: 0, 4: 0, 3: 0, 2: 0, 1: 0 },
  };

  const galleryImages =
    product.images?.map((img: string) =>
      img.startsWith("http") ? img : `${apiMediaUrl}${img}`,
    ) || [];

  const thumbnail = product.thumbnail
    ? product.thumbnail.startsWith("http")
      ? product.thumbnail
      : `${apiMediaUrl}${product.thumbnail}`
    : null;

  const variantImages = useMemo(() => {
    const variant = product.color_variants?.find(
      (item: any) => item?.color === selectedColor,
    );
    return (variant?.images || []).map((img: string) =>
      img.startsWith("http") ? img : `${apiMediaUrl}${img}`,
    );
  }, [apiMediaUrl, product.color_variants, selectedColor]);

  const allImages = variantImages.length > 0
    ? Array.from(new Set([...variantImages, ...galleryImages]))
    : galleryImages.length > 0
      ? galleryImages
      : thumbnail ? [thumbnail] : [];

  const originalImageUrl = (imageUrl: string) =>
    apiMediaUrl && imageUrl.startsWith(apiMediaUrl) ? imageUrl.slice(apiMediaUrl.length) : imageUrl;
  const imageAlt = (imageUrl: string, index: number) => {
    if (thumbnail && imageUrl === thumbnail) return product.thumbnail_alt || product.name;
    const originalUrl = originalImageUrl(imageUrl);
    return product.image_alts?.[originalUrl] || product.image_alts?.[imageUrl] || `${product.name} – ảnh ${index + 1}`;
  };
  const imageCaption = (imageUrl: string) => {
    if (thumbnail && imageUrl === thumbnail) return product.thumbnail_caption || '';
    const originalUrl = originalImageUrl(imageUrl);
    return product.image_captions?.[originalUrl] || product.image_captions?.[imageUrl] || '';
  };

  const handleColorSelect = (color: string, index: number) => {
    setSelectedColor(color);
    setSelectedColorName(product.color_names?.[index] || "");
    setMainImageIndex(0);
  };

  const handleAddToCart = () => {
    // Validate required addon groups
    if (product.addon_groups && product.addon_groups.length > 0) {
      // Build price map & blocked set (same logic as render)
      const priceMap: Record<
        number,
        { additional_price: number; is_available: boolean }
      > = {};
      (product.addon_prices || []).forEach((p: any) => {
        priceMap[p.option_id] = {
          additional_price: p.additional_price || 0,
          is_available: p.is_available ?? true,
        };
      });

      const addonConstraints: {
        option_id: number;
        blocked_option_id: number;
      }[] = product.addon_constraints || [];
      const blockedOptionIds = new Set<number>();
      Object.values(selectedAddons).forEach((selectedOptId) => {
        if (!selectedOptId) return;
        addonConstraints.forEach((c) => {
          if (c.option_id === selectedOptId)
            blockedOptionIds.add(c.blocked_option_id);
        });
      });

      const missing = product.addon_groups.filter((g: any) => {
        if (!g.is_required || selectedAddons[g.id]) return false;
        // Check if group has any selectable option
        const availableOptions = (g.options || []).filter(
          (opt: any) => priceMap[opt.id]?.is_available !== false,
        );
        const selectableOptions = availableOptions.filter(
          (opt: any) => !blockedOptionIds.has(opt.id),
        );
        // Skip validation if NO selectable options exist (all blocked/unavailable)
        return selectableOptions.length > 0;
      });

      if (missing.length > 0) {
        alert(`Vui lòng chọn: ${missing.map((g: any) => g.name).join(", ")}`);
        return;
      }
    }

    // Build addon details from selected addons
    const addonDetails: {
      groupName: string;
      optionName: string;
      price: number;
    }[] = [];
    let addonTotal = 0;

    if (product.addon_groups && product.addon_prices) {
      const priceMap: Record<number, number> = {};
      (product.addon_prices || []).forEach((p: any) => {
        priceMap[p.option_id] = p.additional_price || 0;
      });

      product.addon_groups.forEach((group: any) => {
        const selectedOptionId = selectedAddons[group.id];
        if (selectedOptionId) {
          const opt = (group.options || []).find(
            (o: any) => o.id === selectedOptionId,
          );
          if (opt) {
            const price = priceMap[opt.id] || 0;
            addonDetails.push({
              groupName: group.name,
              optionName: opt.name,
              price,
            });
            addonTotal += price;
          }
        }
      });
    }

    const cartItem = {
      productId: product.id,
      name: product.name,
      slug: product.slug,
      image: allImages[0] || "",
      price: Number(product.price),
      salePrice: product.sale_price ? Number(product.sale_price) : null,
      quantity,
      color: selectedColor,
      colorName: selectedColorName,
      addons: addonDetails,
      addonTotal,
    };

    addItem(cartItem);
    alert(`Đã thêm ${product.name} vào giỏ hàng!`);
  };

  const handleSubmitReview = async (e: React.FormEvent) => {
    e.preventDefault();
    if (
      !reviewForm.customer_name ||
      !reviewForm.customer_phone ||
      !reviewForm.rating
    )
      return;

    setSubmitting(true);
    try {
      await publicApi.submitReview({
        product_id: product.id,
        ...reviewForm,
        images: reviewImages.length > 0 ? reviewImages : undefined,
      });
      setSubmitted(true);
      setShowReviewForm(false);
    } catch (err) {
      alert("Có lỗi xảy ra. Vui lòng thử lại.");
    } finally {
      setSubmitting(false);
    }
  };

  const specs = [
    { label: "Thương hiệu", value: product.brand },
    { label: "SKU", value: product.sku },
    {
      label: "Giới tính",
      value: (() => {
        const gMap: Record<string, string> = {
          nam: "Nam",
          nu: "Nữ",
          unisex: "Unisex",
        };
        const g = product.gender;
        if (Array.isArray(g))
          return g.map((v: string) => gMap[v] || v).join(", ");
        return gMap[g as string] || g;
      })(),
    },
    { label: "Trọng lượng", value: product.weight },
    { label: "Độ rộng gọng", value: product.frame_width },
    { label: "Độ rộng mắt kính", value: product.lens_width },
    { label: "Chiều cao mắt kính", value: product.lens_height },
    { label: "Độ rộng cầu mũi", value: product.bridge_width },
    { label: "Chiều dài gọng tai", value: product.temple_length },
  ].filter((s) => s.value);

  return (
    <div className="product-detail">
      {/* Main Section: Gallery + Info */}
      <div className="product-detail__main">
        {/* Gallery */}
        <div className="product-gallery">
          <div className="product-gallery__main">
            {allImages.length > 0 ? (
              <Image
                src={allImages[mainImageIndex]}
                alt={imageAlt(allImages[mainImageIndex], mainImageIndex)}
                fill
                priority
                sizes="(max-width: 768px) 100vw, 600px"
                style={{ objectFit: "contain" }}
              />
            ) : (
              <div className="product-gallery__placeholder">
                <RiGlassesLine />
              </div>
            )}
            {allImages.length > 1 && (
              <>
                <button
                  className="product-gallery__nav product-gallery__nav--prev"
                  onClick={() =>
                    setMainImageIndex((i) =>
                      i > 0 ? i - 1 : allImages.length - 1,
                    )
                  }
                >
                  <FiChevronLeft />
                </button>
                <button
                  className="product-gallery__nav product-gallery__nav--next"
                  onClick={() =>
                    setMainImageIndex((i) =>
                      i < allImages.length - 1 ? i + 1 : 0,
                    )
                  }
                >
                  <FiChevronRight />
                </button>
              </>
            )}
            <div className="product-gallery__badges">
              {product.is_new && <span className="badge-new">Mới</span>}
              {product.sale_price && <span className="badge-sale">Sale</span>}
              {product.is_featured && (
                <span className="badge-featured">Hot</span>
              )}
            </div>
          </div>
          {allImages[mainImageIndex] && imageCaption(allImages[mainImageIndex]) && (
            <p className="product-gallery__caption">{imageCaption(allImages[mainImageIndex])}</p>
          )}
          {allImages.length > 1 && (
            <div className="product-gallery__thumbs">
              {allImages.map((img: string, i: number) => (
                <button
                  key={i}
                  className={`product-gallery__thumb ${i === mainImageIndex ? "product-gallery__thumb--active" : ""}`}
                  onClick={() => setMainImageIndex(i)}
                >
                  <Image src={img} alt={imageAlt(img, i)} width={72} height={72} style={{ objectFit: 'contain', objectPosition: 'center' }} />
                </button>
              ))}
            </div>
          )}
        </div>

        {/* Product Info */}
        <div className="product-info">
          {product.category && (
            <Link
              href={productCategoryUrl(product.category)}
              className="product-info__category"
            >
              {product.category.name}
            </Link>
          )}
          <h1 className="product-info__name">{product.name}</h1>

          {/* Rating summary */}
          {stats.count > 0 && (
            <div
              className="product-info__rating"
              onClick={() => setActiveTab("reviews")}
            >
              <StarDisplay rating={Math.round(stats.average)} />
              <span className="product-info__rating-text">
                {stats.average} ({stats.count} đánh giá)
              </span>
            </div>
          )}

          {/* Price */}
          <div className="product-info__price">
            <span className="product-info__price-current">
              {formatPrice(currentSalePrice || currentBasePrice)}
            </span>
            {currentSalePrice && (
              <>
                <span className="product-info__price-original">
                  {formatPrice(currentBasePrice)}
                </span>
                <span className="product-info__discount">
                  -
                  {Math.round(
                    ((currentBasePrice - currentSalePrice) / currentBasePrice) *
                      100,
                  )}
                  %
                </span>
              </>
            )}
          </div>

          {/* Short description */}
          {product.description && (
            <div className="product-info__desc">
              {product.description.includes("- ") ? (
                <ul className="product-info__desc-list">
                  {product.description
                    .split(/(?:^|\n)\s*-\s*/)
                    .filter(Boolean)
                    .map((line: string, i: number) => (
                      <li key={i}>{line.trim()}</li>
                    ))}
                </ul>
              ) : (
                <p>{product.description}</p>
              )}
            </div>
          )}

          {/* Color Selection */}
          {product.colors && product.colors.length > 0 && (
            <div className="product-info__variant">
              <label className="product-info__variant-label">
                Màu sắc: <strong>{selectedColorName || selectedColor}</strong>
              </label>
              <div className="product-info__colors">
                {product.colors.map((color: string, i: number) => (
                  <button
                    key={i}
                    className={`color-swatch ${selectedColor === color ? "color-swatch--active" : ""}`}
                    style={{
                      backgroundColor:
                        color === "transparent" ? "#f5f5dc" : color,
                    }}
                    onClick={() => handleColorSelect(color, i)}
                    title={product.color_names?.[i] || color}
                  >
                    {selectedColor === color && <FiCheck />}
                  </button>
                ))}
              </div>
            </div>
          )}

          {/* Quantity */}
          <div className="product-info__variant">
            <label className="product-info__variant-label">Số lượng:</label>
            <div className="quantity-selector">
              <button onClick={() => setQuantity((q) => Math.max(1, q - 1))}>
                −
              </button>
              <input
                type="number"
                value={quantity}
                onChange={(e) =>
                  setQuantity(Math.max(1, parseInt(e.target.value) || 1))
                }
                min="1"
              />
              <button onClick={() => setQuantity((q) => q + 1)}>+</button>
            </div>
          </div>

          {/* Stock status */}
          <div className="product-info__stock">
            {product.stock > 0 ? (
              <span className="stock-badge stock-badge--in">
                Còn hàng ({product.stock})
              </span>
            ) : (
              <span className="stock-badge stock-badge--out">Hết hàng</span>
            )}
          </div>

          {/* Actions */}
          <div className="product-info__actions">
            <button
              className="btn btn-primary btn-lg product-info__cart-btn"
              onClick={handleAddToCart}
              disabled={product.stock <= 0}
            >
              <FiShoppingBag /> Thêm vào giỏ hàng
            </button>
            <button
              className="btn btn-accent product-info__tryon-btn"
              onClick={() => setShowTryOn(true)}
            >
              <FiCamera /> Đeo thử kính
            </button>
          </div>
          <Link className="product-info__tryon-link" href="/thu-kinh-ao">
            Thử thêm nhiều gọng kính online <FiArrowRight aria-hidden="true" />
          </Link>

          {/* Product Addons / Variants */}
          {product.addon_groups &&
            product.addon_groups.length > 0 &&
            (() => {
              // Build price map from product-specific prices
              const priceMap: Record<
                number,
                { additional_price: number; is_available: boolean }
              > = {};
              (product.addon_prices || []).forEach((p: any) => {
                priceMap[p.option_id] = {
                  additional_price: p.additional_price || 0,
                  is_available: p.is_available ?? true,
                };
              });

              // Build blocked set from constraints + selected options
              const addonConstraints: {
                option_id: number;
                blocked_option_id: number;
              }[] = product.addon_constraints || [];
              const blockedOptionIds = new Set<number>();
              const blockReasons: Record<number, string> = {};

              // For each selected option, find what it blocks
              Object.values(selectedAddons).forEach((selectedOptId) => {
                if (!selectedOptId) return;
                addonConstraints.forEach((c) => {
                  if (c.option_id === selectedOptId) {
                    blockedOptionIds.add(c.blocked_option_id);
                    // Find source option name for tooltip
                    const sourceOpt = product.addon_groups
                      ?.flatMap((g: any) => g.options || [])
                      .find((o: any) => o.id === selectedOptId);
                    if (sourceOpt) {
                      blockReasons[c.blocked_option_id] = sourceOpt.name;
                    }
                  }
                });
              });

              return (
                <div className="product-addons">
                  <h4 className="product-addons__title">Tuỳ chọn thêm</h4>
                  {product.addon_groups.map((group: any) => {
                    // Filter to only available options
                    const availableOptions = (group.options || []).filter(
                      (opt: any) => priceMap[opt.id]?.is_available !== false,
                    );
                    if (availableOptions.length === 0) return null;

                    return (
                      <div key={group.id} className="product-addon-group">
                        <label className="product-addon-group__label">
                          {group.name}
                          {group.is_required && (
                            <span className="addon-required">*</span>
                          )}
                        </label>
                        <div className="product-addon-group__options">
                          {availableOptions.map((opt: any) => {
                            const isSelected =
                              selectedAddons[group.id] === opt.id;
                            const isBlocked = blockedOptionIds.has(opt.id);
                            const price =
                              priceMap[opt.id]?.additional_price || 0;
                            const groupHasPricing = availableOptions.some(
                              (o: any) =>
                                (priceMap[o.id]?.additional_price || 0) > 0,
                            );

                            return (
                              <button
                                key={opt.id}
                                className={`addon-option ${isSelected ? "addon-option--active" : ""} ${isBlocked ? "addon-option--blocked" : ""}`}
                                disabled={isBlocked}
                                title={
                                  isBlocked
                                    ? `Không khả dụng khi chọn "${blockReasons[opt.id]}"`
                                    : ""
                                }
                                onClick={() => {
                                  if (isBlocked) return;
                                  const newAddons = {
                                    ...selectedAddons,
                                    [group.id]: isSelected ? null : opt.id,
                                  };

                                  // Auto-deselect options that become blocked by this selection
                                  if (!isSelected) {
                                    const newlyBlocked = new Set<number>();
                                    addonConstraints.forEach((c) => {
                                      if (c.option_id === opt.id)
                                        newlyBlocked.add(c.blocked_option_id);
                                    });
                                    // Check all other groups
                                    product.addon_groups.forEach(
                                      (otherGroup: any) => {
                                        if (otherGroup.id === group.id) return;
                                        const selectedInOther =
                                          newAddons[otherGroup.id];
                                        if (
                                          selectedInOther &&
                                          newlyBlocked.has(selectedInOther)
                                        ) {
                                          newAddons[otherGroup.id] = null;
                                        }
                                      },
                                    );
                                  }

                                  setSelectedAddons(newAddons);
                                }}
                              >
                                <span className="addon-option__name">
                                  {opt.name}
                                </span>
                                {isBlocked ? (
                                  <span
                                    className="addon-option__price"
                                    style={{
                                      color: "rgba(200,50,50,0.7)",
                                      fontSize: "0.65rem",
                                    }}
                                  >
                                    Không khả dụng
                                  </span>
                                ) : groupHasPricing ? (
                                  <span className="addon-option__price">
                                    {price > 0
                                      ? `+${formatPrice(price)}`
                                      : "Miễn phí"}
                                  </span>
                                ) : null}
                              </button>
                            );
                          })}
                        </div>
                      </div>
                    );
                  })}
                </div>
              );
            })()}

          {/* Trust badges inline */}
          <div className="product-info__trust">
            <div className="product-trust-item">
              <FiCheckCircle /> Tận tâm chăm sóc đôi mắt của bạn
            </div>
            <div className="product-trust-item">
              <FiTruck /> Miễn phí vận chuyển từ 250K
            </div>
            <div className="product-trust-item">
              <FiRefreshCw /> Đổi trả 15 ngày
            </div>
            <div className="product-trust-item">
              <FiShield /> Ưu đãi thành viên độc quyền
            </div>
          </div>
        </div>
      </div>

      {/* Tabs */}
      <div className="product-tabs">
        <div className="product-tabs__header">
          <button
            className={`product-tabs__tab ${activeTab === "description" ? "product-tabs__tab--active" : ""}`}
            onClick={() => setActiveTab("description")}
          >
            Mô tả
          </button>
          <button
            className={`product-tabs__tab ${activeTab === "specs" ? "product-tabs__tab--active" : ""}`}
            onClick={() => setActiveTab("specs")}
          >
            Thông số
          </button>
          <button
            className={`product-tabs__tab ${activeTab === "reviews" ? "product-tabs__tab--active" : ""}`}
            onClick={() => setActiveTab("reviews")}
          >
            Đánh giá ({stats.count})
          </button>
          {product.faqs && product.faqs.length > 0 && (
            <button
              className={`product-tabs__tab ${activeTab === "faq" ? "product-tabs__tab--active" : ""}`}
              onClick={() => setActiveTab("faq")}
            >
              FAQ Hỏi Đáp
            </button>
          )}
        </div>

        <div className="product-tabs__content">
          {/* Description Tab */}
          {activeTab === "description" && (
            <div className="product-tab-content">
              {product.content ? (
                <div
                  className="rich-content"
                  dangerouslySetInnerHTML={{ __html: product.content }}
                />
              ) : (
                <p style={{ color: "rgba(255,255,255,0.5)" }}>
                  Chưa có mô tả chi tiết.
                </p>
              )}
            </div>
          )}

          {/* Specs Tab */}
          {activeTab === "specs" && (
            <div className="product-tab-content">
              {specs.length > 0 ? (
                <table className="specs-table">
                  <tbody>
                    {specs.map((spec, i) => (
                      <tr key={i}>
                        <td className="specs-table__label">{spec.label}</td>
                        <td className="specs-table__value">{spec.value}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              ) : (
                <p style={{ color: "rgba(255,255,255,0.5)" }}>
                  Chưa có thông số kỹ thuật.
                </p>
              )}
            </div>
          )}

          {/* Reviews Tab */}
          {activeTab === "reviews" && (
            <div className="product-tab-content">
              {/* Review Stats */}
              <div className="review-stats">
                <div className="review-stats__summary">
                  <div className="review-stats__avg">
                    {stats.average || "0"}
                  </div>
                  <StarDisplay rating={Math.round(stats.average)} size={20} />
                  <div className="review-stats__count">
                    {stats.count} đánh giá
                  </div>
                </div>
                <div className="review-stats__bars">
                  {[5, 4, 3, 2, 1].map((star) => {
                    const count = stats.distribution?.[star] || 0;
                    const percent =
                      stats.count > 0 ? (count / stats.count) * 100 : 0;
                    return (
                      <div key={star} className="review-bar">
                        <span className="review-bar__label">{star} ★</span>
                        <div className="review-bar__track">
                          <div
                            className="review-bar__fill"
                            style={{ width: `${percent}%` }}
                          />
                        </div>
                        <span className="review-bar__count">{count}</span>
                      </div>
                    );
                  })}
                </div>
              </div>

              {/* Write review button */}
              {!showReviewForm && !submitted && (
                <button
                  className="btn btn-primary"
                  style={{ marginBottom: "24px" }}
                  onClick={() => setShowReviewForm(true)}
                >
                  <FiStar /> Viết đánh giá
                </button>
              )}

              {submitted && (
                <div className="review-success">
                  <FiCheck /> Cảm ơn bạn! Đánh giá đã được gửi và đang chờ
                  duyệt.
                </div>
              )}

              {/* Review Form */}
              {showReviewForm && (
                <form className="review-form" onSubmit={handleSubmitReview}>
                  <h3 className="review-form__title">Viết đánh giá của bạn</h3>

                  <div className="review-form__group">
                    <label>Đánh giá *</label>
                    <StarRatingInput
                      value={reviewForm.rating}
                      onChange={(rating) =>
                        setReviewForm((f) => ({ ...f, rating }))
                      }
                    />
                  </div>

                  <div className="review-form__row">
                    <div className="review-form__group">
                      <label>Họ tên *</label>
                      <input
                        type="text"
                        required
                        placeholder="Nhập họ tên"
                        value={reviewForm.customer_name}
                        onChange={(e) =>
                          setReviewForm((f) => ({
                            ...f,
                            customer_name: e.target.value,
                          }))
                        }
                      />
                    </div>
                    <div className="review-form__group">
                      <label>Số điện thoại *</label>
                      <input
                        type="tel"
                        required
                        placeholder="Nhập SĐT"
                        value={reviewForm.customer_phone}
                        onChange={(e) =>
                          setReviewForm((f) => ({
                            ...f,
                            customer_phone: e.target.value,
                          }))
                        }
                      />
                    </div>
                  </div>

                  <div className="review-form__group">
                    <label>Nội dung đánh giá</label>
                    <textarea
                      placeholder="Chia sẻ trải nghiệm của bạn với sản phẩm..."
                      rows={4}
                      value={reviewForm.comment}
                      onChange={(e) =>
                        setReviewForm((f) => ({
                          ...f,
                          comment: e.target.value,
                        }))
                      }
                    />
                  </div>

                  <div className="review-form__group">
                    <label>Ảnh đánh giá</label>
                    <div className="review-form__images">
                      {reviewImages.map((file, i) => (
                        <div key={i} className="review-form__image-preview">
                          <img src={URL.createObjectURL(file)} alt={`Ảnh đánh giá ${i + 1}`} />
                          <button
                            type="button"
                            onClick={() =>
                              setReviewImages((imgs) =>
                                imgs.filter((_, idx) => idx !== i),
                              )
                            }
                          >
                            <FiX />
                          </button>
                        </div>
                      ))}
                      {reviewImages.length < 5 && (
                        <>
                          <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp,image/gif"
                            multiple
                            id="review-image-upload"
                            style={{ display: "none" }}
                            onChange={(e) => {
                              const files = Array.from(e.target.files || []);
                              const remaining = 5 - reviewImages.length;
                              const toAdd = files.slice(0, remaining);
                              if (toAdd.length > 0) {
                                setReviewImages((prev) => [...prev, ...toAdd]);
                              }
                              e.target.value = "";
                            }}
                          />
                          <button
                            type="button"
                            className="review-form__add-image"
                            onClick={() =>
                              document
                                .getElementById("review-image-upload")
                                ?.click()
                            }
                          >
                            <FiCamera />
                            <span>Thêm ảnh</span>
                          </button>
                        </>
                      )}
                    </div>
                    <span
                      style={{
                        fontSize: "0.75rem",
                        color: "var(--color-gray-400)",
                        marginTop: "4px",
                      }}
                    >
                      Tối đa 5 ảnh, mỗi ảnh không quá 5MB
                    </span>
                  </div>

                  <div className="review-form__actions">
                    <button
                      type="submit"
                      className="btn btn-primary"
                      disabled={submitting}
                    >
                      {submitting ? "Đang gửi..." : "Gửi đánh giá"}
                    </button>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={() => setShowReviewForm(false)}
                    >
                      Hủy
                    </button>
                  </div>
                </form>
              )}

              {/* Review List */}
              <div className="review-list">
                {reviews.length === 0 && !submitted ? (
                  <div className="review-empty">
                    <p>Chưa có đánh giá nào. Hãy là người đầu tiên!</p>
                  </div>
                ) : (
                  reviews.map((review: any) => (
                    <div key={review.id} className="review-item">
                      <div className="review-item__header">
                        <div className="review-item__author">
                          <div className="review-item__avatar">
                            {review.customer_name.charAt(0)}
                          </div>
                          <div>
                            <div className="review-item__name">
                              {review.customer_name}
                            </div>
                            <StarDisplay rating={review.rating} />
                          </div>
                        </div>
                        <div className="review-item__date">
                          {new Date(review.created_at).toLocaleDateString(
                            "vi-VN",
                          )}
                        </div>
                      </div>
                      {review.comment && (
                        <p className="review-item__comment">{review.comment}</p>
                      )}
                      {review.images && review.images.length > 0 && (
                        <div className="review-item__images">
                          {review.images.map((img: string, i: number) => (
                            <Image
                              key={i}
                              src={
                                img.startsWith("http")
                                  ? img
                                  : `${apiMediaUrl}${img}`
                              }
                              alt={`Ảnh đánh giá của ${review.customer_name} ${i + 1}`}
                              width={80}
                              height={80}
                              style={{ objectFit: 'cover', borderRadius: '4px' }}
                              className="review-item__image"
                            />
                          ))}
                        </div>
                      )}
                      {review.admin_reply && (
                        <div className="review-item__reply">
                          <strong>Glass Eyewear:</strong> {review.admin_reply}
                        </div>
                      )}
                    </div>
                  ))
                )}
              </div>
            </div>
          )}

          {/* FAQ Tab */}
          {activeTab === "faq" && (
            <div className="product-tab-content">
              {product.faqs && product.faqs.length > 0 ? (
                <div
                  style={{
                    display: "flex",
                    flexDirection: "column",
                    gap: "16px",
                  }}
                >
                  {product.faqs.map((faq: any, idx: number) => (
                    <div
                      key={idx}
                      style={{
                        background: "rgba(255,255,255,0.03)",
                        border: "1px solid rgba(255,255,255,0.1)",
                        borderRadius: "12px",
                        padding: "24px",
                      }}
                    >
                      <h4
                        style={{
                          color: "var(--color-gold)",
                          fontSize: "1.125rem",
                          marginBottom: "12px",
                          display: "flex",
                          alignItems: "flex-start",
                          gap: "8px",
                        }}
                      >
                        <span style={{ fontSize: "1.25rem", opacity: 0.5 }}>
                          Q:
                        </span>
                        {faq.question}
                      </h4>
                      <p
                        style={{
                          color: "rgba(255,255,255,0.7)",
                          lineHeight: 1.6,
                          margin: 0,
                          display: "flex",
                          gap: "8px",
                        }}
                      >
                        <strong style={{ color: "#fff", opacity: 0.3 }}>
                          A:
                        </strong>
                        <span>{faq.answer}</span>
                      </p>
                    </div>
                  ))}
                </div>
              ) : (
                <div style={{ color: "rgba(255,255,255,0.5)" }}>
                  Không có câu hỏi thường gặp nào cho sản phẩm này.
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      {/* Try-On Modal */}
      {showTryOn && (
        <TryOnModal
          isOpen
          onClose={() => setShowTryOn(false)}
          product={{
            id: product.id,
            name: product.name,
            thumbnail: allImages[0] || "",
            price: Number(product.price),
            sale_price: product.sale_price ? Number(product.sale_price) : null,
            colors: product.colors || [],
            color_names: product.color_names || [],
            images: product.images || [],
            color_variants: product.color_variants || [],
          }}
          selectedColor={selectedColor}
        />
      )}

      {/* Related Products */}
      <RelatedProducts
        currentProductId={product.id}
        apiMediaUrl={apiMediaUrl}
      />
    </div>
  );
}

/* ── Related Products Slider ── */
function RelatedProducts({
  currentProductId,
  apiMediaUrl,
}: {
  currentProductId: number;
  apiMediaUrl: string;
}) {
  const [products, setProducts] = useState<any[]>([]);
  const sliderRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!currentProductId) return;
    publicApi
      .getRelatedProducts(currentProductId, { per_page: "10" })
      .then((res: any) => {
        const items = (Array.isArray(res?.data) ? res.data : Array.isArray(res) ? res : []).filter(
          (p: any) => p.id !== currentProductId,
        );
        setProducts(items);
      })
      .catch(() => {});
  }, [currentProductId]);

  if (products.length === 0) return null;

  const scroll = (dir: number) => {
    if (!sliderRef.current) return;
    sliderRef.current.scrollBy({ left: dir * 280, behavior: "smooth" });
  };

  const getImg = (p: any) => {
    const src = p.thumbnail || p.images?.[0];
    if (!src) return null;
    return src.startsWith("http") ? src : `${apiMediaUrl}${src}`;
  };

  return (
    <section className="related-products">
      <div className="container">
        <div className="related-products__header">
          <h2 className="related-products__title">Sản Phẩm Liên Quan</h2>
          <div className="related-products__nav">
            <button
              onClick={() => scroll(-1)}
              className="related-products__arrow"
            >
              <FiChevronLeft />
            </button>
            <button
              onClick={() => scroll(1)}
              className="related-products__arrow"
            >
              <FiChevronRight />
            </button>
          </div>
        </div>
        <div className="related-products__slider" ref={sliderRef}>
          {products.map((p: any) => {
            const img = getImg(p);
            const discount = p.sale_price
              ? Math.round(((p.price - p.sale_price) / p.price) * 100)
              : 0;
            return (
              <Link
                key={p.id}
                href={`/san-pham/${p.slug}`}
                className="related-products__card"
              >
                <div className="related-products__img">
                  {img ? (
                    <Image
                      src={img}
                      alt={p.thumbnail_alt || p.name}
                      fill
                      sizes="(max-width: 768px) 50vw, 220px"
                      style={{ objectFit: "contain", objectPosition: "center" }}
                    />
                  ) : (
                    <RiGlassesLine />
                  )}
                  {discount > 0 && (
                    <span className="related-products__badge">
                      -{discount}%
                    </span>
                  )}
                </div>
                <div className="related-products__info">
                  <h3 className="related-products__name">{p.name}</h3>
                  <div className="related-products__price">
                    <span className="related-products__price-current">
                      {formatPrice(p.sale_price || p.price)}
                    </span>
                    {p.sale_price && (
                      <span className="related-products__price-original">
                        {formatPrice(p.price)}
                      </span>
                    )}
                  </div>
                </div>
              </Link>
            );
          })}
        </div>
      </div>
    </section>
  );
}
