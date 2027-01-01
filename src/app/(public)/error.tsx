'use client';

import Link from 'next/link';

/** Shown with a 5xx status when the backend is temporarily unavailable. */
export default function PublicError({ reset }: { error: Error; reset: () => void }) {
  return (
    <section className="section" style={{ paddingTop: 'calc(var(--header-height) + var(--space-4xl))', minHeight: '70vh' }}>
      <div className="container" style={{ textAlign: 'center' }}>
        <h1 className="section__title">Trang đang tạm gián đoạn</h1>
        <p className="section__subtitle">Hệ thống đang bận, bạn vui lòng thử lại sau ít phút.</p>
        <div style={{ display: 'flex', gap: 'var(--space-md)', justifyContent: 'center', marginTop: 'var(--space-xl)' }}>
          <button type="button" className="btn btn-primary" onClick={() => { reset(); window.location.reload(); }}>Thử lại</button>
          <Link href="/" className="btn btn-secondary">Về trang chủ</Link>
        </div>
      </div>
    </section>
  );
}
