import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash, generateKeyPairSync, verify } from 'node:crypto';
import { Solosmartpay } from '../index.js';

const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048, publicKeyEncoding: { type: 'spki', format: 'pem' }, privateKeyEncoding: { type: 'pkcs8', format: 'pem' } });
const sha = (v) => createHash('sha256').update(v).digest('hex');
const client = () => new Solosmartpay({ clientId: 'cid_1', clientSecret: 'sec', privateKey, baseUrl: 'https://pay.example.com/v1/' });

test('signed mode signs the exact request, reuses the token and renews it once on 401', async () => {
  const calls = [];
  let tokens = 0;
  let reject = false;
  globalThis.fetch = async (url, init) => {
    calls.push({ url, ...init });
    if (url.endsWith('/access-token')) return new Response(JSON.stringify({ access_token: `ssp_access_${++tokens}`, expires_in: 900, sandbox: true }));
    if (reject) { reject = false; return new Response('{}', { status: 401 }); }
    return new Response(JSON.stringify({ data: { id: 'x' } }));
  };
  const ssp = client();
  await ssp.createQris({ amount: 5000, idempotencyKey: 'order-0001' });
  await ssp.getQris('x?a');
  assert.equal(tokens, 1);
  assert.equal(await ssp.sandboxMode(), true);
  for (const c of calls) {
    const access = c.headers.Authorization?.slice(7) ?? '';
    const { pathname, search } = new URL(c.url);
    const canonical = ['cid_1', c.method, pathname + search, sha(c.body ?? ''), c.headers['X-Timestamp'], c.headers['X-Nonce'], sha(access)].join('\n');
    assert.ok(verify('sha256', Buffer.from(canonical), publicKey, Buffer.from(c.headers['X-Signature'], 'base64')), c.url);
    assert.equal(c.headers['X-API-Token'], undefined);
  }
  assert.equal(new Set(calls.map((c) => c.headers['X-Nonce'])).size, calls.length);

  reject = true;
  await ssp.getQris('x');
  assert.equal(tokens, 2);
});

test('signed mode needs all three values', () => {
  assert.throws(() => new Solosmartpay({ clientId: 'cid_1', baseUrl: 'https://pay.example.com/v1' }), /wajib diisi bersama/);
});

test('plain http is refused except for localhost', () => {
  const make = (baseUrl) => new Solosmartpay({ clientId: 'cid_1', clientSecret: 'sec', privateKey, baseUrl });
  assert.throws(() => make('http://pay.example.com/v1'), /https/);
  assert.throws(() => make('ftp://pay.example.com/v1'), /https/);
  assert.throws(() => make('not a url'), /https/);
  assert.doesNotThrow(() => make('https://pay.example.com/v1'));
  assert.doesNotThrow(() => make('http://localhost:8000/v1'));
  assert.doesNotThrow(() => make('http://127.0.0.1:8000/v1'));
});

test('merchantId is sent with the token exchange only, and only when given', async () => {
  const seen = [];
  globalThis.fetch = async (url, init) => {
    seen.push({ url, merchant: init.headers['X-Merchant-ID'] });
    return url.endsWith('/access-token') ? new Response(JSON.stringify({ access_token: 'ssp_access_x', expires_in: 900 })) : new Response(JSON.stringify({ data: { id: 'x' } }));
  };
  await new Solosmartpay({ clientId: 'cid_1', clientSecret: 'sec', privateKey, merchantId: 4, baseUrl: 'https://pay.example.com/v1/' }).getQris('x');
  assert.equal(seen[0].merchant, '4');
  assert.equal(seen[1].merchant, undefined);
  seen.length = 0;
  await client().getQris('x');
  assert.equal(seen[0].merchant, undefined);
});
