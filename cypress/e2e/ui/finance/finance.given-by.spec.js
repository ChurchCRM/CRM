/// <reference types="cypress" />

// Seed: Rhonda Diaz (44) is in the Diaz family (9).
describe("Treasurer records who in a family gave", () => {
    const createdKeys = [];
    const createdPeople = [];
    let showGivenBy;

    const groupOf = (key) => cy.request(`/api/payments/pledges/${encodeURIComponent(key)}`).its("body");

    const enterCashPayment = (amount) => {
        cy.get(".fund-row").first().find(".fund-select").select("General Fund");
        cy.get(".fund-row").first().find(".fund-amount").clear().type(String(amount));
        cy.get("#Method").select("CASH");
        cy.intercept("POST", "**/api/payments/pledges").as("save");
        cy.get("#savePledgeBtn").click();
        return cy.wait("@save").then(({ response }) => {
            expect(response.statusCode).to.equal(200);
            createdKeys.push(response.body.groupKey);
            return response.body.groupKey;
        });
    };

    const pickGiver = (typed, label) => {
        cy.get("#FamilyName-ts-control").type(typed);
        cy.get(".ts-dropdown .option").contains(label).click();
    };

    before(() => {
        cy.useChurchTimeZone();
        cy.getSystemConfig("bFinanceShowGivenBy").then((value) => {
            showGivenBy = value;
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.useHostTimeZone();
        cy.restoreSystemConfig("bFinanceShowGivenBy", showGivenBy);
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.cleanupPeople(createdPeople));
    });

    it("credits a cash gift to one member picked by name, who then sees it on the family's history and their own card", () => {
        cy.visit("/finance/pledge/new?type=Payment");
        cy.get("#anonymousGiverNote").should("be.visible");
        pickGiver("Rhonda", "Rhonda Diaz");
        cy.get("#anonymousGiverNote").should("not.be.visible");
        cy.get("#FamilyName").should("have.value", "person:44");

        enterCashPayment(61.5).then((key) => {
            groupOf(key).should("include", { personId: 44, familyId: 9 });

            cy.visit("/people/family/9?fyid=0");
            cy.get("#pledge-payment-v2-table tbody tr").filter(':contains("61.50")').should("contain", "Rhonda Diaz");

            cy.visit("/people/view/44");
            cy.get("#person-giving-ytd").should("contain", "61.50");
            cy.get("#household-giving-ytd").should("contain", "61.50");
        });
    });

    it("credits a gift to the whole household when the family is picked", () => {
        cy.visit("/finance/pledge/new?type=Payment&familyId=9");
        cy.get("#FamilyName").should("have.value", "family:9");
        cy.get("#CreditTo").should("not.exist");
        enterCashPayment(17).then((key) => groupOf(key).should("include", { personId: null, familyId: 9 }));
    });

    it("records a gift with no giver as anonymous", () => {
        cy.visit("/finance/pledge/new?type=Payment");
        cy.get("#anonymousGiverNote").should("be.visible");
        enterCashPayment(18).then((key) => groupOf(key).should("include", { personId: null, familyId: 0 }));
    });

    it("keeps a gift with the person it is credited to while Show Given by is off, and says so", () => {
        cy.visit("/finance/pledge/new?type=Payment&personId=44");
        enterCashPayment(24).then((key) => {
            cy.setSystemConfig("bFinanceShowGivenBy", "0");
            cy.visit(`/finance/pledge/${encodeURIComponent(key)}/edit`);
            cy.get("#FamilyName").should("be.disabled");
            cy.get("#FamilyName-ts-control").closest(".ts-wrapper").should("contain", "Rhonda Diaz");
            cy.get("#lockedGiverNote").should("be.visible");
            cy.get("#anonymousGiverNote").should("not.exist");
            cy.get(".fund-row").first().find(".fund-amount").clear().type("25");
            cy.intercept("PUT", "**/api/payments/*").as("update");
            cy.get("#savePledgeBtn").click();
            cy.wait("@update").then(({ request, response }) => {
                expect(response.statusCode).to.eq(200);
                const sent = typeof request.body === "string" ? JSON.parse(request.body) : request.body;
                expect(sent).not.to.have.property("PersonID");
                expect(sent).not.to.have.property("FamilyID");
            });
            groupOf(key).should("include", { personId: 44, familyId: 9 });
            cy.restoreSystemConfig("bFinanceShowGivenBy", showGivenBy);
        });
    });

    it("saves a pledge credited to a person while Show Given by is off", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/api/payments/pledges",
            {
                type: "Pledge",
                iMethod: "CASH",
                Date: "2026-01-01",
                FYID: 30,
                FamilyID: null,
                PersonID: 44,
                schedule: "Once",
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 120, NonDeductible: 0, Comment: "" }]),
            },
            200,
        )
            .its("body.groupKey")
            .then((key) => {
                createdKeys.push(key);
                cy.setSystemConfig("bFinanceShowGivenBy", "0");
                cy.visit(`/finance/pledge/${encodeURIComponent(key)}/edit`);
                cy.get("#FamilyName").should("be.disabled");
                cy.get(".fund-row").first().find(".fund-amount").clear().type("130");
                cy.intercept("PUT", "**/api/payments/*").as("update");
                cy.get("#savePledgeBtn").click();
                cy.wait("@update").its("response.statusCode").should("eq", 200);
                groupOf(key).should("include", { personId: 44, familyId: 9 });
                cy.restoreSystemConfig("bFinanceShowGivenBy", showGivenBy);
            });
    });

    it("refuses a pledge with no giver, in the form and the API", () => {
        cy.visit("/finance/pledge/new?type=Pledge");
        cy.get("#anonymousGiverNote").should("not.exist");
        cy.contains("label", "Given by").find(".text-danger").should("exist");
        cy.get(".fund-row").first().find(".fund-select").select("General Fund");
        cy.get(".fund-row").first().find(".fund-amount").clear().type("120");
        cy.intercept("POST", "**/api/payments/pledges", cy.spy().as("save"));
        cy.get("#savePledgeBtn").click();
        cy.contains("Choose who made this pledge.").should("be.visible");
        cy.get("@save").should("not.have.been.called");

        cy.makePrivateAdminAPICall(
            "POST",
            "/api/payments/pledges",
            {
                type: "Pledge",
                iMethod: "CASH",
                Date: "2026-01-01",
                FYID: 30,
                FamilyID: null,
                schedule: "Once",
                FundSplit: JSON.stringify([{ FundID: "1", Amount: 120, NonDeductible: 0, Comment: "" }]),
            },
            400,
        )
            .its("body.error")
            .should("contain", "Choose who made this pledge.");
    });

    it("opens Add Payment from a person's Finance menu credited to that person", () => {
        cy.visit("/people/view/44");
        cy.get("#person-finance-dropdown").click();
        cy.contains(".dropdown-item", "Add Payment").click();
        cy.location("search").should("contain", "personId=44");
        cy.get("#FamilyName").should("have.value", "person:44");
        enterCashPayment(19).then((key) => groupOf(key).should("include", { personId: 44, familyId: 9 }));

        cy.visit("/people/view/44");
        cy.get("#person-finance-dropdown").click();
        cy.contains(".dropdown-item", "View Giving History").click();
        cy.get("#nav-item-giving").should("have.class", "active");
    });

    it("credits a person who has no family on their own", () => {
        cy.visit("/PersonEditor.php");
        cy.get("#FirstName").type("Solo");
        cy.get("#LastName").type(`Giver ${Date.now()}`);
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);

                cy.visit(`/finance/pledge/new?type=Payment&personId=${personId}`);
                cy.get("#FamilyName").should("have.value", `person:${personId}`);
                cy.get("#anonymousGiverNote").should("not.be.visible");
                enterCashPayment(21).then((key) => groupOf(key).should("include", { personId, familyId: 0 }));
            });
    });

    it("shows family names as text in the move-gifts confirmation", () => {
        cy.intercept("GET", "**/api/payments/person/44/family-change", {
            currentFamily: { familyId: 1, name: "<i>Campbell</i>" },
            oldFamilies: [{ familyId: 9, name: "<b>Diaz</b>", rows: 2 }],
        });
        cy.visit("/people/view/44");
        cy.get("#nav-item-giving").click();
        cy.get('[data-cy="family-change"] button').click();
        cy.get(".bootbox-confirm .bootbox-body")
            .should("contain", "from the <b>Diaz</b> family to the <i>Campbell</i> family")
            .and(($body) => expect($body.find("b, i")).to.have.length(0));
        cy.get(".bootbox-confirm .bootbox-cancel").click();
        cy.get(".bootbox-confirm").should("not.exist");
    });

    it("shows family names with an apostrophe as written in the move-gifts offer", () => {
        cy.intercept("GET", "**/api/payments/person/44/family-change", {
            currentFamily: { familyId: 9, name: "O'Brien" },
            oldFamilies: [{ familyId: 1, name: "D'Arcy", rows: 2 }],
        });
        cy.visit("/people/view/44");
        cy.get("#nav-item-giving").click();
        cy.get('[data-cy="family-change"]')
            .should("contain", "still with the D'Arcy family")
            .find("button")
            .should("have.text", "Move them to O'Brien");
    });

    it("offers to move this year's gifts when the giver has moved to another family", () => {
        cy.visit("/PersonEditor.php");
        cy.get("#FirstName").type("Mover");
        cy.get("#LastName").type(`D11 ${Date.now()}`);
        cy.get("#familyId").select("9", { force: true });
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const personId = Number(pathname.split("/").pop());
                createdPeople.push(personId);

                cy.visit(`/finance/pledge/new?type=Payment&personId=${personId}`);
                enterCashPayment(23).then((key) => {
                    cy.visit(`/PersonEditor.php?PersonID=${personId}`);
                    cy.get("#familyId").select("1", { force: true });
                    cy.get("button[name='PersonSubmit']").click();

                    // The browser session with its CSRF token: swapping cookie jars while the
                    // person page still loads lets a late response replace the restored session.
                    cy.sessionCsrfToken().then((csrfToken) =>
                        cy
                            .request({
                                method: "POST",
                                url: `/api/payments/person/${personId}/family-change`,
                                body: { fromFamilyId: 9, toFamilyId: 2 },
                                headers: { "X-CSRF-Token": csrfToken },
                                failOnStatusCode: false,
                            })
                            .its("status")
                            .should("eq", 409),
                    );
                    groupOf(key).should("include", { personId, familyId: 9 });
                    // Settle the session before the token-less request, with the same
                    // page-load guard as the 409 request above: if a late response from
                    // the still-loading person page replaces the restored session, this
                    // request fails auth (401) instead of reaching the CSRF check that
                    // must reject it (403).
                    cy.sessionCsrfToken().then(() =>
                        cy
                            .request({
                                method: "POST",
                                url: `/api/payments/person/${personId}/family-change`,
                                body: { fromFamilyId: 9, toFamilyId: 1 },
                                failOnStatusCode: false,
                            })
                            .its("status")
                            .should("eq", 403),
                    );

                    cy.intercept("GET", "**/api/payments/person/*/list*").as("personGifts");
                    cy.visit(`/people/view/${personId}`);
                    cy.wait("@personGifts").its("request.url").should("contain", "fyid=0");
                    cy.get("#nav-item-giving").click();
                    cy.get('[data-cy="family-change"]').should("have.length", 1).and("contain", "Diaz").find("button").click();
                    cy.get(".bootbox-confirm").should("contain", "Move this person's gifts and pledges for this year from the Diaz family to the Campbell family?").find(".bootbox-cancel").click();
                    cy.get(".bootbox-confirm").should("not.exist");
                    groupOf(key).should("include", { personId, familyId: 9 });

                    cy.get('[data-cy="family-change"] button').click();
                    cy.get(".bootbox-confirm").find(".bootbox-accept").click();
                    cy.get('[data-cy="family-change"]').should("not.exist");
                    groupOf(key).should("include", { personId, familyId: 1 });
                });
            });
    });
});
