const { setTimeout: delay } = require('node:timers/promises');

// A replaced container drops pooled keep-alive sockets and needs a moment on the published port.
async function request(url, signal) {
    for (let attempt = 1; ; attempt++) {
        try {
            return await fetch(url, { redirect: 'manual', signal });
        } catch (error) {
            if (attempt === 10 || signal?.aborted) {
                throw error;
            }
            await delay(1000, undefined, { signal });
        }
    }
}

function retryDelay(header) {
    if (header === null) {
        return 5000;
    }
    if (/^\d+$/.test(header.trim())) {
        return Math.max(1000, Number(header) * 1000);
    }
    const date = Date.parse(header);
    return Number.isFinite(date) ? Math.max(1000, date - Date.now()) : 5000;
}

// Apache can be healthy while the app is still rebuilding its first-boot schema.
async function requestRoot(url, label, timeoutMs = 60000) {
    const deadline = performance.now() + timeoutMs;
    const signal = AbortSignal.timeout(timeoutMs);
    let body;
    const timeoutError = () => new Error(`${label}: GET / answered 503; the app does not serve its root before the retry deadline\n${body}`);

    for (;;) {
        let response;
        try {
            response = await request(url, signal);
        } catch (error) {
            if (signal.aborted && body !== undefined) {
                throw timeoutError();
            }
            throw error;
        }
        if (response.status !== 503) {
            return response;
        }
        body = await response.text().catch((error) => `Unable to read response body: ${error.message}`);
        const wait = retryDelay(response.headers.get('retry-after'));
        if (wait >= deadline - performance.now() || signal.aborted) {
            throw timeoutError();
        }
        try {
            await delay(wait, undefined, { signal });
        } catch (error) {
            if (signal.aborted) {
                throw timeoutError();
            }
            throw error;
        }
    }
}

module.exports = { request, requestRoot };
