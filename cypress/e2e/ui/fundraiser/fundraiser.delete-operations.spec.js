/// <reference types="cypress" />

// GHSA-3xq9-c86x-cwpp — CSRF guard on fundraiser delete routes.
// Delete operations are now POST-only on the /fundraiser/ MVC module;
// confirmation is client-side (JS confirm dialog) rather than a server-rendered form.
// Uses setupAdminSession() because the admin role bypasses all individual permission
// flags via isAdmin(), making tests resilient to future seed-data changes.
// (The standard seed user also has DeleteRecords=1 today, but admin is more reliable.)
describe("Fundraiser Delete Operations", () => {
    beforeEach(() => cy.setupAdminSession());

    describe("/fundraiser/{id}/donated-items/{itemId}/delete", () => {
        it("rejects POST without a valid CSRF token", () => {
            cy.request({
                method: "POST",
                url: "/fundraiser/1/donated-items/1/delete",
                form: true,
                body: {
                    csrf_token: "bogus",
                },
                failOnStatusCode: false,
            }).its("status").should("eq", 403);
        });

        it("does not accept GET (delete requires POST)", () => {
            // GET to a POST-only route must return 405 Method Not Allowed (Slim / FastRoute).
            cy.request({
                method: "GET",
                url: "/fundraiser/1/donated-items/1/delete",
                followRedirect: false,
                failOnStatusCode: false,
            }).its("status").should("eq", 405);
        });
    });

    describe("/fundraiser/{id}/paddle-numbers/{paddleId}/delete", () => {
        it("rejects POST without a valid CSRF token", () => {
            cy.request({
                method: "POST",
                url: "/fundraiser/1/paddle-numbers/1/delete",
                form: true,
                body: {
                    csrf_token: "bogus",
                },
                failOnStatusCode: false,
            }).its("status").should("eq", 403);
        });

        it("does not accept GET (delete requires POST)", () => {
            // GET to a POST-only route must return 405 Method Not Allowed (Slim / FastRoute).
            cy.request({
                method: "GET",
                url: "/fundraiser/1/paddle-numbers/1/delete",
                followRedirect: false,
                failOnStatusCode: false,
            }).its("status").should("eq", 405);
        });
    });
});

// Issue #10684: fundraiser resources use ManageFundraisers; person/family
// DeleteRecords is not an additional requirement. Positive tests use the
// existing standard account (ManageFundraisers=1) and a non-existent record
// ID (0), so they verify the guarded route without deleting seeded data.
// A ManageFundraisers=1/DeleteRecords=0 fixture is not currently seeded;
// that cross-role integration case must be verified once such a fixture exists.
describe("Fundraiser delete routes use the shared ManageFundraisers gate", () => {
    beforeEach(() => cy.setupStandardSession());

    const extractCsrf = (html) => {
        const match = html.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i);
        expect(match, "CSRF synchronizer token in the fundraiser editor").to.not.be.null;
        return match[1];
    };

    [
        {
            url: "/fundraiser/1/donated-items/0/delete",
            target: "/fundraiser/editor/1",
        },
        {
            url: "/fundraiser/1/paddle-numbers/0/delete",
            target: "/fundraiser/1/paddle-numbers",
        },
    ].forEach(({ url, target }) => {
        it(`accepts a manager's POST on ${url} with a valid CSRF token`, () => {
            cy.request("/fundraiser/1/donated-items/editor").then(({ body }) => {
                cy.request({
                    method: "POST",
                    url,
                    form: true,
                    followRedirect: false,
                    failOnStatusCode: false,
                    body: { csrf_token: extractCsrf(body) },
                }).then((resp) => {
                    expect(resp.status).to.eq(302);
                    expect(resp.headers.location).to.include(target);
                });
            });
        });
    });
});

describe("Fundraiser delete confirmation", () => {
    let fundraiserId;

    const form = () => cy.get(`form[action$="/fundraiser/${fundraiserId}/delete"]`);

    const confirmDelete = () => {
        form().closest(".dropdown").find('[data-bs-toggle="dropdown"]').click();
        form().find('button[type="submit"]').click();
        cy.get(".bootbox-confirm").should("be.visible").find(".bootbox-accept").click();
    };

    const addItem = (title) => {
        const url = `/fundraiser/${fundraiserId}/donated-items/editor`;
        cy.request(url).then(({ body }) => {
            const token = Cypress.$(body).find('input[name="csrf_token"]').val();
            cy.request({ method: "POST", url, form: true, body: { csrf_token: token, Item: "A1", Title: title } });
        });
    };

    const removeItems = () => {
        cy.request(`/fundraiser/editor/${fundraiserId}`).then(({ body }) => {
            const token = Cypress.$(body).find('input[name="csrf_token"]').val();
            [...body.matchAll(/donated-items\/(\d+)\/delete/g)].forEach(([, itemId]) => {
                cy.request({
                    method: "POST",
                    url: `/fundraiser/${fundraiserId}/donated-items/${itemId}/delete`,
                    form: true,
                    body: { csrf_token: token },
                });
            });
        });
    };

    const addBuyer = () => {
        const url = `/fundraiser/${fundraiserId}/paddle-numbers/editor`;
        cy.request(url).then(({ body }) => {
            const token = Cypress.$(body).find('input[name="csrf_token"]').val();
            cy.request({ method: "POST", url, form: true, followRedirect: false, body: { csrf_token: token, Num: "1", PerID: "2", PaddleNumSubmit: "Save" } });
        });
    };

    const removeBuyers = () => {
        cy.request(`/fundraiser/${fundraiserId}/paddle-numbers`).then(({ body }) => {
            const token = Cypress.$(body).find('input[name="csrf_token"]').val();
            [...body.matchAll(/paddle-numbers\/(\d+)\/delete/g)].forEach(([, paddleId]) => {
                cy.request({
                    method: "POST",
                    url: `/fundraiser/${fundraiserId}/paddle-numbers/${paddleId}/delete`,
                    form: true,
                    body: { csrf_token: token },
                });
            });
        });
    };

    beforeEach(() => {
        cy.setupAdminSession();
        cy.request("/fundraiser/editor").then(({ body }) => {
            const token = Cypress.$(body).find('input[name="csrf_token"]').val();
            cy.request({
                method: "POST",
                url: "/fundraiser/editor",
                form: true,
                followRedirect: false,
                body: {
                    csrf_token: token,
                    Date: new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10),
                    Title: "CY Confirm Fundraiser",
                    Status: "Planning",
                    Type: "Auction",
                    FundRaiserSubmit: "Save",
                },
            }).then(({ headers }) => {
                fundraiserId = headers.location.match(/editor\/(\d+)/)[1];
            });
        });
    });

    afterEach(() => {
        removeItems();
        removeBuyers();
        cy.request("/fundraiser/").then(({ body }) => {
            const form = Cypress.$(body).find(`form[action$="/fundraiser/${fundraiserId}/delete"]`);
            if (form.length) {
                cy.request({
                    method: "POST",
                    url: `/fundraiser/${fundraiserId}/delete`,
                    form: true,
                    body: { csrf_token: form.find('input[name="csrf_token"]').val() },
                });
            }
        });
    });

    it("keeps the fundraiser on cancel and submits its CSRF-protected form on accept", () => {
        cy.visit("/fundraiser/");
        cy.intercept("POST", `**/fundraiser/${fundraiserId}/delete`).as("deleteFundraiser");
        form().closest(".dropdown").find('[data-bs-toggle="dropdown"]').click();
        form().find('button[type="submit"]').click();
        cy.get(".bootbox-confirm").should("be.visible").find(".bootbox-cancel").click();
        cy.get(".bootbox-confirm").should("not.exist");
        cy.get("@deleteFundraiser.all").should("have.length", 0);
        form().should("exist");

        confirmDelete();
        cy.wait("@deleteFundraiser").then(({ request, response }) => {
            expect(request.body).to.include("csrf_token=");
            expect(response.statusCode).to.eq(302);
        });
        form().should("not.exist");
    });

    it("refuses to delete a fundraiser with a donated item until the item is removed", () => {
        addItem("CY Guarded Quilt");
        cy.intercept("POST", `**/fundraiser/${fundraiserId}/delete`).as("deleteFundraiser");

        cy.visit("/fundraiser/");
        confirmDelete();
        cy.wait("@deleteFundraiser");
        cy.waitForNotification(
            "Cannot delete fundraiser: 1 donated items are still associated. Remove the items first.",
        );
        form().should("exist");
        cy.request(`/api/fundraisers/${fundraiserId}`).its("body.fundraiser.title").should("eq", "CY Confirm Fundraiser");
        cy.request(`/fundraiser/editor/${fundraiserId}`).its("body").should("include", "CY Guarded Quilt");

        removeItems();
        cy.visit("/fundraiser/");
        cy.get("#crm-global-message").should("not.exist");
        confirmDelete();
        cy.wait("@deleteFundraiser");
        form().should("not.exist");
        cy.request({ url: `/api/fundraisers/${fundraiserId}`, failOnStatusCode: false }).its("status").should("eq", 404);
    });

    it("refuses to delete a fundraiser with buyer numbers until they are cleared", () => {
        addBuyer();
        cy.intercept("POST", `**/fundraiser/${fundraiserId}/delete`).as("deleteFundraiser");

        cy.visit("/fundraiser/");
        confirmDelete();
        cy.wait("@deleteFundraiser");
        cy.waitForNotification(
            "Cannot delete fundraiser: 1 buyer numbers are still assigned. Clear the buyer numbers first.",
        );
        form().should("exist");
        cy.request({ url: `/api/fundraisers/${fundraiserId}`, failOnStatusCode: false })
            .its("body.fundraiser.title")
            .should("eq", "CY Confirm Fundraiser");

        removeBuyers();
        cy.visit("/fundraiser/");
        cy.get("#crm-global-message").should("not.exist");
        confirmDelete();
        cy.wait("@deleteFundraiser");
        form().should("not.exist");
    });
});
