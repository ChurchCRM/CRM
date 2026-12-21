/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";

// Seeded in cypress/data/seed.sql. Fundraiser 1 stays empty so create/delete tests can use it.
const SEEDED_AUCTION = 3;
const SEEDED_RAFFLE = 5;

const raisedThisYear = () =>
    cy
        .contains(".card-sm", "Raised This Fiscal Year")
        .find(".fw-medium")
        .invoke("text")
        .then((text) => Number(text.replace(/[^0-9.]/g, "")));

/**
 * E2E tests for the /fundraiser/* Slim MVC module.
 *
 * Seed data (cypress/data/seed.sql):
 *   - fundraiser_fr ID 1: "2016 Car Wash" (Youth Car Wash), with no items or paddles
 *   - later fundraisers have donated items, paddles, and one multibuy
 *   - tests that create items or paddles use fundraiser 1
 *
 * All routes require ManageFundraisers. tony.wade (standard session) has
 * ManageFundraisers=1 and is used throughout.
 *
 * PDF report tests use cy.request (shares the browser session cookie) instead
 * of cy.visit because PDFs cannot be rendered in Cypress.
 */

describe("Fund Raiser", () => {
    const invalidBuyerPaddleIds = [];

    beforeEach(() => cy.setupStandardSession());

    after(() => {
        if (invalidBuyerPaddleIds.length === 0) {
            return;
        }

        cy.setupStandardSession();
        cy.request("/fundraiser/1/paddle-numbers/editor").then((page) => {
            const token = extractCsrf(page.body);
            invalidBuyerPaddleIds.forEach((paddleId) => {
                cy.request({
                    method: "POST",
                    url: `/fundraiser/1/paddle-numbers/${paddleId}/delete`,
                    form: true,
                    followRedirect: false,
                    body: { csrf_token: token },
                });
            });
        });
    });

    // -----------------------------------------------------------------------
    // Listing
    // -----------------------------------------------------------------------

    it("View By Filter Date ", () => {
        cy.visit("/fundraiser/?dateStart=2015-01-01&dateEnd=2017-01-01");
        cy.contains("Fundraiser Listing");
        cy.contains("2016 Car Wash");
    });

    // -----------------------------------------------------------------------
    // Create / Edit fundraiser
    // -----------------------------------------------------------------------

    it("Create new FundRaiser", () => {
        cy.visit("/fundraiser/editor");
        cy.contains("Create New Fundraiser");

        cy.get('#Title').type('Summer Car Wash');
        cy.get('#Description').type('This is the youth carwash');
        // Click the form submit input (Save)
        cy.get('input[name="FundRaiserSubmit"]').click();

        // After a successful save the editor reloads at /fundraiser/editor/{id}
        cy.url().should('include', '/fundraiser/editor/');
        // Click the Add Donated Item link
        cy.contains('a', 'Add Donated Item').click();

        cy.url().should('include', '/donated-items/editor');
        // Wait up to 10 s for the form to render (page loads TomSelect for Donor dropdown)
        cy.get('#Item', { timeout: 10000 }).should('be.visible').type('Soap for the Car wash');
        cy.get('#Title').type('Soap');
        cy.get('#EstPrice').type('20');
        cy.get('input[name="DonatedItemSubmit"]').click();
        cy.url().should('include', '/fundraiser/editor/');
        cy.contains("Soap for the Car wash");
    });

    // -----------------------------------------------------------------------
    // Tier-1 fields (End Date/Status/Type/Goal Amount/Fund) in the editor form
    // -----------------------------------------------------------------------

    it("saves Tier-1 fields via the editor form and they persist on reload", () => {
        cy.request("/fundraiser/editor").then((res) => {
            const token = extractCsrf(res.body);
            cy.request({
                method: "POST",
                url: "/fundraiser/editor",
                form: true,
                followRedirect: false,
                body: {
                    csrf_token: token,
                    Date: "2026-06-01",
                    Title: "CY Tier1 Fields Fundraiser",
                    Description: "",
                    EndDate: "2026-06-03",
                    Status: "Planning",
                    Type: "Gala",
                    GoalAmount: "1500",
                    FundId: "2",
                    FundRaiserSubmit: "Save",
                },
            }).then((post) => {
                expect(post.status).to.eq(302);
                const loc     = post.headers.location || "";
                const idMatch = loc.match(/editor\/(\d+)/);
                expect(idMatch, "redirect contains new fundraiser ID").to.not.be.null;
                const frId = idMatch[1];

                // Use a Cypress-relative path so the subdir baseUrl is
                // applied correctly, avoiding the double-prefix issue where
                // cy.visit('/churchcrm/fundraiser/editor/X') with
                // baseUrl='http://host/churchcrm/' would visit the wrong URL.
                cy.visit(`/fundraiser/editor/${frId}`);
                cy.get("#EndDate").should("have.value", "2026-06-03");
                cy.get("#Status").should("have.value", "Planning");
                cy.get("#Type").should("have.value", "Gala");
                cy.get("#GoalAmount").invoke("val").should("match", /^1500(\.00)?$/);
                cy.get("#FundId").should("have.value", "2");
            });
        });
    });

    it("re-renders the form with a field error when GoalAmount is negative", () => {
        cy.request("/fundraiser/editor").then((res) => {
            const token = extractCsrf(res.body);
            cy.request({
                method: "POST",
                url: "/fundraiser/editor",
                form: true,
                followRedirect: true,
                body: {
                    csrf_token: token,
                    Date: "2026-06-01",
                    Title: "CY Bad Goal Fundraiser",
                    Description: "",
                    GoalAmount: "-100",
                    FundRaiserSubmit: "Save",
                },
            }).then((post) => {
                // Validation failure re-renders the form (200), it does not redirect.
                expect(post.status).to.eq(200);
                expect(post.body).to.include("goalAmount must be non-negative");
            });
        });
    });

    // -----------------------------------------------------------------------
    // Paddle numbers
    // -----------------------------------------------------------------------

    it("suggests an unused paddle number and rejects one another buyer holds", () => {
        cy.request({
            method: "POST",
            url: "/api/fundraisers",
            body: { title: "CY Paddle Numbers" },
            headers: { "Content-Type": "application/json" },
        }).then((res) => {
            const fundraiserId = res.body.fundraiser.id;
            const editor = `/fundraiser/${fundraiserId}/paddle-numbers/editor`;
            const paddleIds = [];
            const savePaddle = (url, num, perId) =>
                cy.request(url).then((page) =>
                    cy.request({
                        method: "POST",
                        url,
                        form: true,
                        followRedirect: false,
                        body: {
                            csrf_token: extractCsrf(page.body),
                            Num: num,
                            PerID: perId,
                            PaddleNumSubmit: "Save",
                        },
                    }),
                );
            const createPaddle = (num, perId) =>
                savePaddle(editor, num, perId).then((post) => {
                    paddleIds.push(post.headers.location.match(/\/editor\/(\d+)$/)[1]);
                });

            createPaddle("2", "2");
            createPaddle("3", "4");

            cy.visit(editor);
            cy.get("#Num").should("have.value", "4");

            savePaddle(editor, "2", "6").then((post) => {
                expect(post.status).to.eq(302);
                expect(post.headers.location).to.match(/\/paddle-numbers\/editor$/);
            });
            cy.request(editor).its("body").should("include", "Buyer number 2 is already taken in this fundraiser.");

            cy.then(() => {
                const paddleId = paddleIds[1];
                savePaddle(`${editor}/${paddleId}`, "2", "4").then((post) => {
                    expect(post.status).to.eq(302);
                    expect(post.headers.location).to.match(new RegExp(`/paddle-numbers/editor/${paddleId}$`));
                });
                cy.request(`${editor}/${paddleId}`).then((page) => {
                    expect(page.body).to.include("Buyer number 2 is already taken in this fundraiser.");
                    expect(page.body).to.match(/id="Num" value="3"/);
                });
            });

            cy.request(editor).then((page) => {
                const token = extractCsrf(page.body);
                paddleIds.forEach((paddleId) => {
                    cy.request({
                        method: "POST",
                        url: `/fundraiser/${fundraiserId}/paddle-numbers/${paddleId}/delete`,
                        form: true,
                        followRedirect: false,
                        body: { csrf_token: token },
                    });
                });
            });
            cy.request({ method: "DELETE", url: `/api/fundraisers/${fundraiserId}` });
        });
    });

    // -----------------------------------------------------------------------
    // Multibuy purchases in totals and item status
    // -----------------------------------------------------------------------

    describe("multibuy purchases", () => {
        const created = {};

        const postForm = (url, body, formPage = url) =>
            cy.request(formPage).then((page) =>
                cy.request({
                    method: "POST",
                    url,
                    form: true,
                    followRedirect: false,
                    body: {
                        csrf_token: extractCsrf(page.body),
                        OriginalPerID: page.body.match(/name="OriginalPerID" value="(\d+)"/)?.[1] ?? "0",
                        ...Object.fromEntries([...page.body.matchAll(/name="(OriginalMBItem\d+)" value="(\d+)"/g)].map((match) => [match[1], match[2]])),
                        ...body,
                    },
                }),
            );

        after(() => {
            const { id, field, paddleUrl } = created;
            if (!id) {
                return;
            }
            cy.setupStandardSession();
            const editor = `/fundraiser/editor/${id}`;
            if (created.paddleWithoutPurchase) {
                postForm(`/fundraiser/${id}/paddle-numbers/${created.paddleWithoutPurchase}/delete`, {}, editor);
            }
            if (paddleUrl) {
                postForm(paddleUrl, { Num: "1", PerID: "2", [field]: "0", PaddleNumSubmit: "Save" });
                const deleteUrl = paddleUrl.replace(/editor\/(\d+)$/, "$1/delete");
                postForm(deleteUrl, {}, editor);
            }
            cy.request(editor).then((page) => {
                const item = page.body.match(/donated-items\/(\d+)\/delete/);
                if (item) {
                    postForm(`/fundraiser/${id}/donated-items/${item[1]}/delete`, {}, editor);
                }
            });
            cy.request({ method: "DELETE", url: `/api/fundraisers/${id}` });
        });

        it("counts multibuy quantity x price in Raised and marks the item Sold", () => {
            const title = `Multibuy totals ${Date.now()}`;
            cy.visit("/fundraiser/");
            raisedThisYear().then((before) => {
                cy.request("POST", "/api/fundraisers", { title, goalAmount: 100 }).then((res) => {
                    const id = res.body.fundraiser.id;
                    created.id = id;
                    const paddleEditor = `/fundraiser/${id}/paddle-numbers/editor`;

                    postForm(`/fundraiser/${id}/donated-items/editor`, {
                        Item: "M1",
                        Title: "Multibuy ornaments",
                        Multibuy: "1",
                        SellPrice: "8",
                        DonatedItemSubmit: "Save",
                    });
                    cy.request(paddleEditor).then((page) => {
                        created.field = page.body.match(/name="(MBItem\d+)"/)[1];
                        postForm(paddleEditor, {
                            Num: "1",
                            PerID: "2",
                            [created.field]: "3",
                            PaddleNumSubmit: "Save",
                        }).then((saved) => {
                            created.paddleUrl = `${paddleEditor}/${saved.headers.location.match(/\/editor\/(\d+)$/)[1]}`;
                        });
                    });

                    cy.then(() => {
                        postForm(paddleEditor, { Num: "2", PerID: "4", PaddleNumSubmit: "Save" }).then((saved) => {
                            created.paddleWithoutPurchase = saved.headers.location.match(/\/editor\/(\d+)$/)[1];
                            const editor = `${paddleEditor}/${created.paddleWithoutPurchase}`;
                            postForm(editor, {
                                Num: "2",
                                PerID: "5",
                                [created.field]: "2",
                                PaddleNumSubmit: "Save",
                            });
                            cy.request(editor).its("body").should("include", "Save the buyer number before entering purchases.");
                            cy.request(editor).its("body").should("match", /<option value="4"\s+selected>/);

                            // A replay of the transfer must not clear the new owner's purchases.
                            const transfer = {
                                Num: "2",
                                PerID: "2",
                                OriginalPerID: "4",
                                [created.field]: "0",
                                PaddleNumSubmit: "Save",
                            };
                            postForm(editor, transfer);
                            postForm(editor, transfer);
                            cy.request(editor).its("body").should("include", "This form expired.");
                            cy.request(editor).its("body").should("match", /<option value="2"\s+selected>/);
                            cy.visit(editor);
                            cy.get(`[name="${created.field}"]`).should("have.value", "3");
                            postForm(
                                `/fundraiser/${id}/paddle-numbers/${created.paddleWithoutPurchase}/delete`,
                                {},
                                `/fundraiser/${id}/paddle-numbers`,
                            ).then(() => {
                                created.paddleWithoutPurchase = null;
                            });
                        });
                    });

                    cy.then(() => {
                        const paddleId = created.paddleUrl.match(/editor\/(\d+)$/)[1];
                        const itemId = created.field.replace("MBItem", "");
                        postForm(created.paddleUrl, { Num: "1", PerID: "4", PaddleNumSubmit: "Save" });
                        cy.request(created.paddleUrl).its("body").should("include", "Recorded history");
                        postForm(`/fundraiser/${id}/paddle-numbers/${paddleId}/delete`, {}, `/fundraiser/${id}/paddle-numbers`);
                        cy.request(`/fundraiser/${id}/paddle-numbers`).its("body").should("include", `/editor/${paddleId}`);
                        postForm(`/fundraiser/${id}/donated-items/${itemId}/delete`, {}, `/fundraiser/editor/${id}`);
                        cy.request(`/fundraiser/editor/${id}`).its("body").should("include", "Multibuy ornaments");
                    });

                    cy.then(() => {
                        const itemId = created.field.replace("MBItem", "");
                        postForm(`/fundraiser/${id}/donated-items/editor/${itemId}`, {
                            Item: "M1",
                            Title: "Multibuy ornaments",
                            Multibuy: "0",
                            SellPrice: "8",
                            DonatedItemSubmit: "Save",
                        });
                        cy.visit(created.paddleUrl);
                        cy.get(`[name="${created.field}"]`).should("have.value", "3");

                        postForm(created.paddleUrl, { Num: "1", PerID: "2", [created.field]: "4", PaddleNumSubmit: "Save" });
                        postForm(created.paddleUrl, {
                            Num: "1",
                            PerID: "2",
                            [`Original${created.field}`]: "3",
                            [created.field]: "0",
                            PaddleNumSubmit: "Save",
                        });
                        cy.request(created.paddleUrl).its("body").should("include", "This form expired.");
                        cy.visit(created.paddleUrl);
                        cy.get(`[name="${created.field}"]`).should("have.value", "4");
                        postForm(created.paddleUrl, { Num: "1", PerID: "2", [created.field]: "3", PaddleNumSubmit: "Save" });
                    });

                    cy.visit(`/fundraiser/view/${id}`);
                    cy.contains(".card", "Fundraising").should("contain.text", "24.00");
                    cy.contains("tr", "Multibuy ornaments")
                        .should("contain.text", "3 × ")
                        .and("contain.text", "Sold")
                        .and("not.contain.text", "Unsold");

                    cy.visit("/fundraiser/");
                    cy.contains("#fundraisers tbody tr", title)
                        .should("contain.text", "24.00")
                        .and("contain.text", "24%");
                    raisedThisYear().should("eq", before + 24);
                });
            });
        });
    });

    describe("single-buyer sale after paddle removal", () => {
        const created = {};

        const postForm = (url, body, formPage = url) =>
            cy.request(formPage).then((page) =>
                cy.request({
                    method: "POST",
                    url,
                    form: true,
                    followRedirect: false,
                    body: { csrf_token: extractCsrf(page.body), ...body },
                }),
            );

        after(() => {
            const { id } = created;
            if (!id) {
                return;
            }
            cy.setupStandardSession();
            const editor = `/fundraiser/editor/${id}`;
            cy.request(editor).then((page) => {
                const item = page.body.match(/donated-items\/(\d+)\/delete/);
                if (item) {
                    postForm(`/fundraiser/${id}/donated-items/${item[1]}/delete`, {}, editor);
                }
            });
            cy.request({ method: "DELETE", url: `/api/fundraisers/${id}` });
        });

        it("keeps the sale on the item, leaves it out of Raised and flags it for review", () => {
            cy.visit("/fundraiser/");
            raisedThisYear().as("raisedBefore");
            cy.request("POST", "/api/fundraisers", { title: `Orphan sale ${Date.now()}`, goalAmount: 100 }).then((res) => {
                const id = res.body.fundraiser.id;
                created.id = id;
                const paddleEditor = `/fundraiser/${id}/paddle-numbers/editor`;

                postForm(paddleEditor, { Num: "1", PerID: "2", PaddleNumSubmit: "Save" }).then((saved) => {
                    const paddleId = saved.headers.location.match(/\/editor\/(\d+)$/)[1];
                    postForm(`/fundraiser/${id}/donated-items/editor`, {
                        Item: "S1",
                        Title: "Single buyer quilt",
                        Buyer: "2",
                        SellPrice: "50",
                        DonatedItemSubmit: "Save",
                    });

                    cy.visit(`/fundraiser/view/${id}`);
                    cy.contains(".card", "Fundraising").should("contain.text", "50.00");
                    cy.contains("tr", "Single buyer quilt").should("contain.text", "Sold");
                    cy.visit("/fundraiser/");
                    cy.get("@raisedBefore").then((before) => raisedThisYear().should("eq", before + 50));

                    postForm(`/fundraiser/${id}/paddle-numbers/${paddleId}/delete`, {}, `/fundraiser/${id}/paddle-numbers`);

                    cy.visit(`/fundraiser/view/${id}`);
                    cy.contains("tr", "Single buyer quilt")
                        .should("contain.text", "50.00")
                        .and("contain.text", "Unassigned")
                        .and("not.contain.text", "Unsold");
                    cy.contains(".card", "Fundraising").should("not.contain.text", "50.00");
                    cy.visit("/fundraiser/");
                    cy.get("@raisedBefore").then((before) => raisedThisYear().should("eq", before));
                });
            });
        });

        it("blocks deleting a fundraiser while a buyer paddle number exists, and allows delete after removing it", () => {
            cy.request("POST", "/api/fundraisers", { title: `Paddle guard ${Date.now()}`, goalAmount: 100 }).then((res) => {
                const id = res.body.fundraiser.id;
                created.id = id;

                postForm(`/fundraiser/${id}/paddle-numbers/editor`, {
                    Num: "1",
                    PerID: "2",
                    PaddleNumSubmit: "Save",
                }).then((saved) => {
                    const paddleId = saved.headers.location.match(/\/editor\/(\d+)$/)[1];

                    cy.request({
                        method: "DELETE",
                        url: `/api/fundraisers/${id}`,
                        failOnStatusCode: false,
                    }).then((delBlocked) => {
                        expect(delBlocked.status).to.eq(409);
                    });

                    postForm(`/fundraiser/${id}/paddle-numbers/${paddleId}/delete`, {}, `/fundraiser/${id}/paddle-numbers`);

                    cy.request({
                        method: "DELETE",
                        url: `/api/fundraisers/${id}`,
                    }).then((delAllowed) => {
                        expect(delAllowed.status).to.eq(200);
                        created.id = null;
                    });
                });
            });
        });
    });

    it("rejects invalid buyer IDs without changing paddle assignments and accepts valid IDs", () => {
        const editor = "/fundraiser/1/paddle-numbers/editor";
        const savePaddle = (url, num, perId) =>
            cy.request(url).then((page) =>
                cy.request({
                    method: "POST",
                    url,
                    form: true,
                    followRedirect: false,
                    body: {
                        csrf_token: extractCsrf(page.body),
                        Num: num,
                        PerID: perId,
                        PaddleNumSubmit: "Save",
                    },
                }),
            );
        const expectInvalidBuyer = (url, num, perId) =>
            savePaddle(url, num, perId).then((post) => {
                expect(post.status).to.eq(302);
                expect(post.headers.location).to.include("/paddle-numbers/editor");
                cy.request(url).its("body").should("include", "Please select a valid buyer.");
            });

        // A negative ID and a positive ID that does not exist must be rejected.
        expectInvalidBuyer(editor, "8101", "-1");
        expectInvalidBuyer(editor, "8102", "99999999");

        // Zero remains the valid Unassigned option; a registered person is valid too.
        savePaddle(editor, "8103", "0").then((post) => {
            const match = post.headers.location.match(/\/editor\/(\d+)$/);
            expect(match, "unassigned paddle is saved").to.not.be.null;
            invalidBuyerPaddleIds.push(match[1]);
        });
        savePaddle(editor, "8104", "2").then((post) => {
            const match = post.headers.location.match(/\/editor\/(\d+)$/);
            expect(match, "registered buyer paddle is saved").to.not.be.null;
            invalidBuyerPaddleIds.push(match[1]);

            // Invalid edits must leave the existing registered buyer assignment intact.
            const paddleId = match[1];
            expectInvalidBuyer(`${editor}/${paddleId}`, "8104", "-2");
            expectInvalidBuyer(`${editor}/${paddleId}`, "8104", "99999999");
            cy.request(`${editor}/${paddleId}`).its("body").should("match", /<option value="2"\s+selected>/);
        });

    });

    // -----------------------------------------------------------------------
    // Paddle reassignment (ORM conversion regression — was raw SQL/RunQuery)
    // -----------------------------------------------------------------------

    it("reassigns a paddle number to a different buyer without error", () => {
        cy.request("/fundraiser/1/paddle-numbers/editor").then((res) => {
            const token = extractCsrf(res.body);
            // Create a paddle for person 2.
            cy.request({
                method: "POST",
                url: "/fundraiser/1/paddle-numbers/editor",
                form: true,
                followRedirect: false,
                body: {
                    csrf_token: token,
                    Num: "501",
                    PerID: "2",
                    PaddleNumSubmit: "Save",
                },
            }).then((createPost) => {
                expect(createPost.status).to.eq(302);
                const paddleId = createPost.headers.location.match(/\/editor\/(\d+)$/)[1];

                // Reassign the same paddle to person 4.
                cy.request(`/fundraiser/1/paddle-numbers/editor/${paddleId}`).then((editRes) => {
                    const reassignToken = extractCsrf(editRes.body);
                    cy.request({
                        method: "POST",
                        url: `/fundraiser/1/paddle-numbers/editor/${paddleId}`,
                        form: true,
                        followRedirect: false,
                        body: {
                            csrf_token: reassignToken,
                            Num: "501",
                            PerID: "4",
                            PaddleNumSubmit: "Save",
                        },
                    }).then((reassignPost) => {
                        expect(reassignPost.status).to.eq(302);
                        expect(reassignPost.headers.location).to.include(
                            `/fundraiser/1/paddle-numbers/editor/${paddleId}`,
                        );
                    });
                });
            });
        });
    });

    // -----------------------------------------------------------------------
    // Donated items
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // CSRF protection (regression for "Invalid security token" on save)
    //
    // Root cause of the original bug: CSRFUtils rotated the token on every
    // render, so a second GET of the editor (e.g. from a relative <img> src
    // that re-hit the route, a prefetch, or a second tab) invalidated the
    // token already embedded in the on-screen form, and the subsequent POST
    // failed with "Invalid security token." The fix makes the token a stable,
    // session-wide synchronizer token and validates every POST via a single
    // group-level CSRFMiddleware instead of per-route inline checks.
    // -----------------------------------------------------------------------

    const extractCsrf = (html) => {
        const m = html.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i);
        expect(m, "csrf_token hidden field present in editor HTML").to.not.be.null;
        return m[1];
    };

    it("reuses one stable CSRF token across repeated editor renders", () => {
        // Two separate GETs of the same editor must return the SAME token.
        // Before the fix each render rotated the token, invalidating the form.
        cy.request("/fundraiser/1/donated-items/editor").then((first) => {
            const tokenA = extractCsrf(first.body);
            cy.request("/fundraiser/1/donated-items/editor").then((second) => {
                const tokenB = extractCsrf(second.body);
                expect(tokenB, "token is reused, not rotated, between renders").to.eq(tokenA);
            });
        });
    });

    it("saves a donated item with a valid CSRF token (no 'Invalid security token')", () => {
        cy.request("/fundraiser/1/donated-items/editor").then((res) => {
            const token = extractCsrf(res.body);
            cy.request({
                method: "POST",
                url: "/fundraiser/1/donated-items/editor",
                form: true,
                followRedirect: false,
                body: {
                    csrf_token: token,
                    Item: "CSRF Regression Item",
                    Title: "Regression",
                    Description: "",
                    Donor: 0,
                    Buyer: 0,
                    Multibuy: 0,
                    SellPrice: 0,
                    EstPrice: 0,
                    MaterialValue: 0,
                    MinimumPrice: 0,
                    PictureURL: "",
                    DonatedItemSubmit: "Save",
                },
            }).then((post) => {
                // Success redirects back to the fundraiser editor; a CSRF failure
                // would instead be a 4xx with the "Invalid security token" body.
                expect(post.status).to.eq(302);
                expect(post.headers.location).to.include("/fundraiser/editor/1");
                expect(post.body).to.not.include("Invalid security token");
            });
        });
    });

    it("saves a donated item with empty price fields (no 500 on blank DECIMAL columns)", () => {
        // Regression: blank price inputs arrive as '' and were passed straight to
        // ->setSellprice('') etc., which the DECIMAL columns reject with a 500
        // (Incorrect decimal value: ''). The route now coerces blanks to 0.0.
        cy.request("/fundraiser/1/donated-items/editor").then((res) => {
            const token = extractCsrf(res.body);
            cy.request({
                method: "POST",
                url: "/fundraiser/1/donated-items/editor",
                form: true,
                followRedirect: false,
                failOnStatusCode: false,
                body: {
                    csrf_token: token,
                    Item: "Empty Price Item",
                    Title: "No Prices",
                    Description: "",
                    Donor: 0,
                    Buyer: 0,
                    Multibuy: 0,
                    SellPrice: "",
                    EstPrice: "",
                    MaterialValue: "",
                    MinimumPrice: "",
                    PictureURL: "",
                    DonatedItemSubmit: "Save",
                },
            }).then((post) => {
                expect(post.status, "blank prices must not 500").to.eq(302);
                expect(post.headers.location).to.include("/fundraiser/editor/1");
            });
        });
    });

    it("rejects a donated-item save with a missing CSRF token (403)", () => {
        cy.request({
            method: "POST",
            url: "/fundraiser/1/donated-items/editor",
            form: true,
            failOnStatusCode: false,
            body: { Item: "No token", DonatedItemSubmit: "Save" },
        }).then((post) => {
            expect(post.status).to.eq(403);
        });
    });

    // -----------------------------------------------------------------------
    // View page (/fundraiser/view/{id}) — PR #9188
    // Creates a new fundraiser via the API (self-contained; does NOT rely on
    // pre-seeded data) then visits the view page and asserts the new-field data
    // is rendered correctly.
    // -----------------------------------------------------------------------

    it("view page renders new-field data for a freshly created fundraiser", () => {
        // Create via the REST API — session cookie from setupStandardSession provides auth.
        cy.request({
            method: "POST",
            url: "/api/fundraisers",
            body: {
                title: "Test Gala E2E",
                description: "Automated test fundraiser",
                status: "Planning",
                type: "Gala",
                goalAmount: 5000,
            },
            headers: { "Content-Type": "application/json" },
        }).then((res) => {
            expect(res.status).to.eq(201);
            const id = res.body.fundraiser.id;
            expect(id).to.be.a("number").and.be.greaterThan(0);

            cy.visit(`/fundraiser/view/${id}`);
            // Title from new record
            cy.contains("Test Gala E2E");
            // At a Glance sidebar card
            cy.contains("At a Glance");
            // Donated Items section
            cy.contains("Donated Items");
            // Edit button visible to ManageFundraisers user — scoped to .btn-primary
            cy.contains("a.btn-primary", "Edit").should("be.visible");
        });
    });

    it("view page hides Bid Sheets/Catalog/Certificates for the seeded raffle but keeps Buyer Statements", () => {
        cy.visit(`/fundraiser/view/${SEEDED_RAFFLE}`);
        cy.contains("Summer Harvest Raffle");
        cy.contains("a", "Bid Sheets").should("not.exist");
        cy.contains("a", "Catalog").should("not.exist");
        cy.contains("a", "Certificates").should("not.exist");
        cy.contains("a", "Buyer Statements").should("exist");
        cy.contains("Donated Items").should("exist");
        cy.contains("a", "Add Item").should("exist");
    });

    it("catalog and certificates routes redirect away for the seeded raffle", () => {
        cy.request({
            url: `/fundraiser/${SEEDED_RAFFLE}/reports/catalog`,
            followRedirect: false,
            failOnStatusCode: false,
        }).then((catalogRes) => {
            expect(catalogRes.status).to.eq(302);
            expect(catalogRes.headers.location).to.include(`/fundraiser/view/${SEEDED_RAFFLE}`);
        });
        cy.request({
            url: `/fundraiser/${SEEDED_RAFFLE}/reports/certificates`,
            followRedirect: false,
            failOnStatusCode: false,
        }).then((certRes) => {
            expect(certRes.status).to.eq(302);
            expect(certRes.headers.location).to.include(`/fundraiser/view/${SEEDED_RAFFLE}`);
        });
    });

    it("bid-sheets route redirects away for the seeded raffle", () => {
        cy.request({
            url: `/fundraiser/${SEEDED_RAFFLE}/reports/bid-sheets`,
            followRedirect: false,
            failOnStatusCode: false,
        }).then((reportRes) => {
            expect(reportRes.status).to.eq(302);
            expect(reportRes.headers.location).to.include(`/fundraiser/view/${SEEDED_RAFFLE}`);
        });
    });

    it("editor page hides report links for the seeded raffle", () => {
        cy.visit(`/fundraiser/editor/${SEEDED_RAFFLE}`);
        cy.contains("Generate Bid Sheets").should("not.exist");
        cy.contains("Generate Catalog").should("not.exist");
        cy.contains("Generate Certificates").should("not.exist");
        cy.contains("a", "Add Donated Item").should("exist");
    });

    it("view page redirects to listing for unknown fundraiser", () => {
        cy.request({
            url: "/fundraiser/view/99999",
            followRedirect: false,
            failOnStatusCode: false,
        }).then((res) => {
            expect(res.status).to.eq(302);
            expect(res.headers.location).to.include("/fundraiser/");
        });
    });

    // -----------------------------------------------------------------------
    // Listing — filter bar smoke test (PR #9188)
    // -----------------------------------------------------------------------

    it("status filter narrows listing without error", () => {
        cy.visit("/fundraiser/?filterStatus=Active");
        cy.get("#fundraisers").should("contain.text", "Summer Harvest Raffle");
        cy.contains("Spring Silent Auction").should("not.exist");
        cy.get("body").should("not.contain", "Fatal error");
        cy.get("body").should("not.contain", "Uncaught");
    });

    it("type filter narrows listing without error", () => {
        cy.visit("/fundraiser/?filterType=Raffle");
        cy.get("body").should("contain.text", "Summer Harvest Raffle");
        cy.get("body").should("not.contain.text", "2016 Car Wash");
        cy.get("body").should("not.contain", "Fatal error");
    });

    // -----------------------------------------------------------------------
    // Listing — archive collapse section (PR #9188)
    // -----------------------------------------------------------------------

    it("listing header reads 'Active Fundraisers' with no status filter", () => {
        cy.visit("/fundraiser/");
        cy.get(".card-title").first().should("contain.text", "Active Fundraisers");
    });

    it("listing header reflects the applied status filter and hides the archive card", () => {
        cy.visit("/fundraiser/?filterStatus=Closed");
        cy.get(".card-title").first().should("contain.text", "Closed Fundraisers");
        cy.get("#fundraisers").should("contain.text", "Spring Silent Auction");
        cy.get("#archiveCollapse").should("not.exist");
    });


    // -----------------------------------------------------------------------
    // PDF report smoke tests
    // cy.request shares the session cookie set by setupStandardSession in
    // beforeEach and is faster than cy.visit for binary responses.
    // -----------------------------------------------------------------------

    it("bid-sheets returns the seeded silent-auction items", () => {
        cy.request({ url: `/fundraiser/${SEEDED_AUCTION}/reports/bid-sheets`, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => {
                expect(lines.join(" ")).to.include("Weekend at the church cabin");
            });
        });
    });

    it("certificates returns the seeded silent-auction items", () => {
        cy.request({ url: `/fundraiser/${SEEDED_AUCTION}/reports/certificates`, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => {
                expect(lines.join(" ")).to.include("Handmade quilt");
            });
        });
    });

    it("catalog returns the seeded silent-auction items", () => {
        cy.request({ url: `/fundraiser/${SEEDED_AUCTION}/reports/catalog`, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => {
                expect(lines.join(" ")).to.include("Spring Silent Auction");
            });
        });
    });

    it("statement returns the seeded silent-auction buyers", () => {
        cy.request({ url: `/fundraiser/${SEEDED_AUCTION}/reports/statement`, encoding: "binary" }).then((response) => {
            expect(response.headers["content-type"]).to.include("application/pdf");
            return pdfText(response.body).then((lines) => {
                expect(lines.join(" ")).to.include("Constance & Marion Hart");
            });
        });
    });
});
