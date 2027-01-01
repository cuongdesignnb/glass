import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';
import test from 'node:test';
import { fetchPublicEntity, isEntityRedirect, nullWhenNotFound, UpstreamError } from '../src/lib/public-entity.ts';
import { firstPageRedirectUrl } from '../src/lib/listing-params.ts';

const read = (path: string) => readFileSync(path, 'utf8');

test('only a real 404 is "not found"; API errors and timeouts are thrown', async (t) => {
  t.mock.method(console, 'error', () => {});
  const server = createServer((req, res) => {
    const code = Number(req.url!.slice(1));
    if (code === 1) return; // never answers
    if (code === 308) { res.writeHead(308, { Location: 'https://mitoo.vn/san-pham/moi?color=%C4%90en' }); return res.end(); }
    res.writeHead(code, { 'Content-Type': 'application/json' });
    res.end(code === 201 ? 'not json' : '{"id":1}');
  });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  const base = `http://127.0.0.1:${(server.address() as any).port}`;

  try {
    assert.deepEqual(await fetchPublicEntity(`${base}/200`), { id: 1 });
    for (const code of [404, 410]) assert.equal(await fetchPublicEntity(`${base}/${code}`), null);
    for (const code of [429, 500, 502, 503, 201]) await assert.rejects(fetchPublicEntity(`${base}/${code}`), UpstreamError);
    await assert.rejects(fetchPublicEntity(`${base}/1`, {}, 50), UpstreamError);

    const redirect = await fetchPublicEntity(`${base}/308`);
    assert.ok(isEntityRedirect(redirect));
    assert.equal(redirect.redirectTo, 'https://mitoo.vn/san-pham/moi?color=%C4%90en');
  } finally {
    server.closeAllConnections();
    server.close();
  }
  await assert.rejects(fetchPublicEntity(`${base}/200`), UpstreamError);
});

test('publicApi failures keep their HTTP status so a 404 can be told apart', () => {
  assert.equal(nullWhenNotFound({ status: 404 }), null);
  assert.throws(() => nullWhenNotFound(Object.assign(new Error('x'), { status: 500 })));
  assert.throws(() => nullWhenNotFound(new TypeError('fetch failed')));
  assert.match(read('src/lib/api.ts'), /\{ status: response\.status \}/);
});

test('public detail routes share the same loader and a 5xx page exists', () => {
  for (const route of ['san-pham/[slug]', 'bai-viet/[slug]', 'bo-suu-tap/[slug]', '[slug]']) {
    assert.match(read(`src/app/(public)/${route}/page.tsx`), /fetchPublicEntity\(/, route);
  }
  assert.match(read('src/app/(public)/error.tsx'), /'use client'/);
});

test('page=1 and invalid page values point to the clean listing URL', () => {
  assert.equal(firstPageRedirectUrl('/san-pham', { page: '1' }), '/san-pham');
  assert.equal(firstPageRedirectUrl('/san-pham', { page: '' }), '/san-pham');
  assert.equal(firstPageRedirectUrl('/san-pham', { page: 'abc' }), '/san-pham');
  assert.equal(
    firstPageRedirectUrl('/san-pham', { page: '1', search: 'kính đen', x: ['a', 'b'] }),
    '/san-pham?search=k%C3%ADnh+%C4%91en&x=a&x=b',
  );
  for (const raw of [{}, { page: '2' }, { color: 'den' }]) assert.equal(firstPageRedirectUrl('/san-pham', raw), null);
});

test('/bo-suu-tap has one h1 in both states while the homepage section stays h2', () => {
  const route = read('src/app/(public)/bo-suu-tap/page.tsx');
  const [populated, empty] = route.split(') : (');
  assert.match(populated, /headingLevel="h1"/);
  assert.equal((empty.match(/<h1/g) || []).length, 1);
  assert.match(read('src/app/(public)/HomeCollections.tsx'), /headingLevel: Heading = 'h2'/);
  assert.doesNotMatch(read('src/app/(public)/page.tsx'), /headingLevel/);
});
