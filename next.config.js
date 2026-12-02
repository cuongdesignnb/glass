const withBundleAnalyzer = require('@next/bundle-analyzer')({
  enabled: process.env.ANALYZE === 'true',
  openAnalyzer: false,
});

/** @type {import('next').NextConfig} */
const nextConfig = {
  typescript: { ignoreBuildErrors: true },
  eslint: { ignoreDuringBuilds: true },
  staticPageGenerationTimeout: 120,
  async redirects() {
    return [
      {
        source: '/gong-kinh',
        destination: '/danh-muc/gong-kinh',
        permanent: true,
      },
      {
        source: '/trong-kinh',
        destination: '/danh-muc/trong-kinh',
        permanent: true,
      },
      // Legacy URLs Google still has from the old site (approved mappings).
      {
        source: '/index.html',
        destination: '/',
        permanent: true,
      },
      {
        source: '/checkout.html',
        destination: '/thanh-toan',
        permanent: true,
      },
      {
        source: '/tin-tuc',
        destination: '/bai-viet',
        permanent: true,
      },
    ];
  },
  images: {
    formats: ['image/webp', 'image/avif'],
    remotePatterns: [
      {
        protocol: 'http',
        hostname: '**',
      },
      {
        protocol: 'https',
        hostname: '**',
      },
    ],
  },
  async headers() {
    return [
      {
        source: '/(.*)',
        headers: [
          {
            key: 'X-Content-Type-Options',
            value: 'nosniff',
          },
          {
            key: 'X-Frame-Options',
            value: 'DENY',
          },
          {
            key: 'X-XSS-Protection',
            value: '1; mode=block',
          },
          {
            key: 'Referrer-Policy',
            value: 'strict-origin-when-cross-origin',
          },
          {
            key: 'Permissions-Policy',
            value: 'microphone=(), geolocation=()',
          },
        ],
      },
    ];
  },
};

module.exports = withBundleAnalyzer(nextConfig);
