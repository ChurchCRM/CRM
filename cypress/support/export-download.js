// A church-sized export answers at once and builds the file after the response.
// These commands wait for that file the way a staff page polls My exports.

function exportIdFrom(response) {
    const body = response.body;
    if (body && typeof body === "object" && body.exportId) {
        return body.exportId;
    }
    if (typeof body === "string") {
        try {
            const parsed = JSON.parse(body);
            if (parsed && parsed.exportId) {
                return parsed.exportId;
            }
        } catch {
            // A direct download or an HTML page has no export id.
        }
    }
    const headers = response.headers || {};
    const location = headers.location || headers.Location || "";
    const match = /[?&]export=(\d+)/.exec(Array.isArray(location) ? String(location[0] || "") : String(location));

    return match ? Number(match[1]) : null;
}

function pollExport(id, left = 60) {
    return cy.request({ url: `/api/exports/${id}`, failOnStatusCode: false }).then((response) => {
        const status = response.body && response.body.status;
        if (status === "ready" || status === "failed") {
            return response.body;
        }
        expect(left, `export ${id} is still ${status || response.status}`).to.be.greaterThan(0);

        // The worker runs after the HTTP response, so the next look has to wait.
        return cy.wait(500).then(() => pollExport(id, left - 1));
    });
}

function fileFor(id, encoding, failOnStatusCode) {
    return pollExport(id).then((job) => {
        expect(job.status, job.error || "export status").to.eq("ready");

        return cy.request({
            url: `/api/exports/${id}/file`,
            encoding,
            failOnStatusCode,
        });
    });
}

Cypress.Commands.add("downloadExport", (options = {}) => {
    const settings = typeof options === "string" ? { url: options } : { ...options };
    const encoding = settings.encoding;
    const failOnStatusCode = settings.failOnStatusCode !== false;
    settings.headers = { ...(settings.headers || {}), Accept: "application/json" };
    settings.followRedirect = false;

    return cy.request(settings).then((response) => {
        const id = exportIdFrom(response);
        if (!id) {
            return response;
        }

        return fileFor(id, encoding, failOnStatusCode);
    });
});

Cypress.Commands.add("exportFile", (id, encoding) => fileFor(id, encoding, true));

Cypress.Commands.add("fileFromIntercept", (interception, encoding) => {
    const response = interception.response || interception;
    const id = exportIdFrom({ body: response.body, headers: response.headers });
    expect(id, "export id").to.be.a("number");

    return fileFor(id, encoding, true);
});

function keyedRequest(key, options) {
    return cy.request({
        failOnStatusCode: false,
        withCredentials: false,
        ...options,
        headers: { Accept: "application/json", ...(options.headers || {}), "x-api-key": key },
    });
}

function pollKeyed(key, id, left = 60) {
    return keyedRequest(key, { url: `/api/exports/${id}` }).then((response) => {
        const status = response.body && response.body.status;
        if (status === "ready" || status === "failed") {
            return response.body;
        }
        expect(left, `export ${id} is still ${status || response.status}`).to.be.greaterThan(0);

        return cy.wait(500).then(() => pollKeyed(key, id, left - 1));
    });
}

Cypress.Commands.add("downloadKeyedExport", (key, url) => keyedRequest(key, { url }).then((response) => {
    const id = exportIdFrom(response);
    expect(id, `export id for ${url}`).to.be.a("number");

    return pollKeyed(key, id).then((job) => {
        expect(job.status, job.error || "export status").to.eq("ready");

        return cy.request({
            url: `/api/exports/${id}/file`,
            withCredentials: false,
            headers: { "x-api-key": key },
            failOnStatusCode: false,
        });
    });
}));
