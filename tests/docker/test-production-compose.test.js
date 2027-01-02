const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const { setTimeout: delay } = require('node:timers/promises');
const { request, requestRoot } = require('./production-compose-http');

const root = 'http://127.0.0.1:18080/';
const unavailable = (body = 'ChurchCRM is getting ready', retryAfter = '1') =>
    new Response(body, { status: 503, headers: { 'Retry-After': retryAfter } });
const redirect = () => new Response(null, { status: 302, headers: { Location: '/session/begin' } });

describe('production compose root startup checks', () => {
    it('retries a transient 503 without following the redirect', async (t) => {
        const times = [];
        const fetch = t.mock.method(globalThis, 'fetch', async (url, options) => {
            assert.equal(url, root);
            assert.equal(options.redirect, 'manual');
            times.push(performance.now());
            return times.length === 1 ? unavailable() : redirect();
        });
        const response = await requestRoot(root, 'first start', 10000);
        assert.equal(response.status, 302);
        assert.equal(response.headers.get('location'), '/session/begin');
        assert.equal(fetch.mock.callCount(), 2);
        assert.ok(times[1] - times[0] >= 950, 'Retry-After delay was honored');
    });

    it('reports the last 503 body without retrying past the deadline', async (t) => {
        let count = 0;
        const fetch = t.mock.method(globalThis, 'fetch', async () =>
            ++count === 1 ? unavailable('first body') : unavailable('last body', '60'));
        await assert.rejects(
            requestRoot(root, 'after container replacement', 10000),
            (error) => {
                assert.match(error.message, /after container replacement: GET \/ answered 503/);
                assert.match(error.message, /retry deadline\nlast body/);
                assert.doesNotMatch(error.message, /first body/);
                return true;
            },
        );
        assert.equal(fetch.mock.callCount(), 2);
    });

    it('does not hide a non-retryable 500 or a redirect to setup', async (t) => {
        for (const response of [
            new Response('server error', { status: 500 }),
            new Response(null, { status: 302, headers: { Location: '/setup/' } }),
        ]) {
            const fetch = t.mock.method(globalThis, 'fetch', async () => response);
            assert.equal(await requestRoot(root, 'first start'), response);
            assert.equal(fetch.mock.callCount(), 1);
            fetch.mock.restore();
        }
    });

    it('does not retry a 503 on setup or on the older image check', async (t) => {
        const fetch = t.mock.method(globalThis, 'fetch', async () => unavailable());
        assert.equal((await request(root + 'setup/')).status, 503);
        assert.equal((await request(root)).status, 503);
        assert.equal(fetch.mock.callCount(), 2);
    });

    it('uses the default retry delay when Retry-After is absent or invalid', async (t) => {
        for (const headers of [{}, { 'Retry-After': 'invalid' }]) {
            const fetch = t.mock.method(globalThis, 'fetch', async () => new Response('not ready', { status: 503, headers }));
            await assert.rejects(requestRoot(root, 'first start', 4000), /retry deadline\nnot ready/);
            assert.equal(fetch.mock.callCount(), 1);
            fetch.mock.restore();
        }
    });

    it('honors an HTTP-date Retry-After beyond the deadline', async (t) => {
        const fetch = t.mock.method(globalThis, 'fetch', async () =>
            unavailable('not ready', new Date(Date.now() + 120000).toUTCString()));
        await assert.rejects(requestRoot(root, 'first start', 10000), /retry deadline\nnot ready/);
        assert.equal(fetch.mock.callCount(), 1);
    });

    it('bounds a stalled fetch after receiving the getting-ready page', async (t) => {
        let count = 0;
        t.mock.method(globalThis, 'fetch', async (_url, { signal }) => {
            if (++count === 1) {
                return unavailable();
            }
            await delay(60000, undefined, { signal });
            throw new Error('not reached');
        });
        await assert.rejects(requestRoot(root, 'first start', 3000), /retry deadline\nChurchCRM is getting ready/);
        assert.equal(count, 2);
    });
});
