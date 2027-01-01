/// <reference types="cypress" />

import { pdfText } from "../../../support/pdf-text";
import { letterRun } from "../../../support/run-name";

// A spouse's own envelope number credits the gift to that person, and the family follows.
describe("Treasurer uses a person's envelope number", () => {
    const PERSON_ENVELOPE = 8801;
    const FAMILY_ENVELOPE = 8802;
    const families = [];
    const createdKeys = [];
    let familyId;
    let personId;
    let useEnvelopes;
    let personEnvelopes;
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

    before(() => {
        cy.useChurchTimeZone();
        cy.getSystemConfig("bUseDonationEnvelopes").then((value) => {
            useEnvelopes = value;
        });
        cy.getSystemConfig("bPersonEnvelopeNumbers").then((value) => {
            personEnvelopes = value;
        });
        cy.getSystemConfig("bFinanceShowGivenBy").then((value) => {
            showGivenBy = value;
        });
        cy.setSystemConfig("bUseDonationEnvelopes", "1");
        cy.setSystemConfig("bPersonEnvelopeNumbers", "1");
        cy.setSystemConfig("bFinanceShowGivenBy", "1");

        cy.setupAdminSession();
        const name = `Env${letterRun()}`;
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(name);
        cy.get('input[name="FirstName1"]').type("Ada");
        cy.get('select[name="Classification1"]').select("1", { force: true });
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname")
            .should("match", /\/people\/family\/\d+$/)
            .then((pathname) => {
                familyId = Number(pathname.split("/").pop());
                families.push(familyId);
                return cy.request(`/people/family/${familyId}/edit`);
            })
            .then(({ body }) => {
                const form = new DOMParser().parseFromString(String(body), "text/html").querySelector("#familyEditor");
                personId = Number(new FormData(form).get("PersonID1"));
                expect(personId).to.be.greaterThan(0);
                return cy.request(`/people/person/${personId}/edit`);
            })
            .then(({ body }) => {
                const form = new DOMParser().parseFromString(String(body), "text/html").querySelector("#personEditor");
                const values = Object.fromEntries(new FormData(form).entries());
                values.PersonSubmit = "";
                values.EnvID = String(PERSON_ENVELOPE);
                return cy.request({
                    method: "POST",
                    url: `/people/person/${personId}/edit`,
                    form: true,
                    body: values,
                    followRedirect: false,
                });
            })
            .its("status")
            .should("eq", 302);
        cy.then(() => cy.setFamilyEnvelope(familyId, FAMILY_ENVELOPE));
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.useHostTimeZone();
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
        cy.then(() => cy.cleanupFamilies(families));
        cy.then(() => {
            cy.restoreSystemConfig("bUseDonationEnvelopes", useEnvelopes);
            cy.restoreSystemConfig("bPersonEnvelopeNumbers", personEnvelopes);
            cy.restoreSystemConfig("bFinanceShowGivenBy", showGivenBy);
        });
    });

    it("saves the number on the person and credits a gift to them when that number is typed", () => {
        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#EnvID").clear().type(String(PERSON_ENVELOPE));
        cy.get("button[name='PersonSubmit']").click();
        cy.location("pathname").should("include", `/people/view/${personId}`);
        cy.contains(`Envelope #${PERSON_ENVELOPE}`).should("exist");
        cy.request(`/api/person/${personId}`).its("body.Envelope").should("eq", PERSON_ENVELOPE);

        cy.visit("/finance/payment/new");
        cy.get("#anonymousGiverNote").should("be.visible");
        cy.get("#FamilyName-ts-control").type(`00${PERSON_ENVELOPE}`);
        cy.get(".ts-dropdown .option").contains(`#${PERSON_ENVELOPE}`).click();
        cy.get("#FamilyName").should("have.value", `person:${personId}`);
        cy.get("#anonymousGiverNote").should("not.be.visible");

        enterCashPayment(42).then((key) => {
            groupOf(key).should("include", { personId, familyId });
        });
    });

    it("still finds a family by its envelope, and will not give the person that same number", () => {
        cy.setFamilyEnvelope(familyId, FAMILY_ENVELOPE);
        cy.setupAdminSession();

        cy.visit("/finance/payment/new");
        cy.get("#FamilyName-ts-control").type(String(FAMILY_ENVELOPE));
        cy.get(".ts-dropdown .option").contains(`#${FAMILY_ENVELOPE}`).click();
        cy.get("#FamilyName").should("have.value", `family:${familyId}`);

        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#EnvID").clear().type(String(FAMILY_ENVELOPE));
        cy.get("button[name='PersonSubmit']").click();
        cy.get("#EnvIDError").should("contain", "already assigned to a family");
        cy.request(`/api/person/${personId}`).its("body.Envelope").should("eq", PERSON_ENVELOPE);
    });

    it("shows the person in Envelope Manager and on that report, and leaves the family report as it was", () => {
        cy.visit("/finance/envelopes");
        cy.get("#showFamilies").should("be.checked");
        cy.get("input[name^='personEnvelopes']").should("not.exist");
        cy.contains("button", "Update Family Records").should("exist");

        cy.get("#showPeople").check();
        cy.contains("#envelope-filter button", "Apply").click();
        cy.location("search").should("include", "show=people");
        const personField = () => cy.get(`input[name="personEnvelopes[${personId}]"]`);
        personField().should("have.value", String(PERSON_ENVELOPE));
        cy.contains("button", "Update Envelopes").should("exist");
        cy.get('a[href*="show=people"]').should("exist");

        personField().clear().type(String(FAMILY_ENVELOPE));
        cy.contains("button", "Update Envelopes").click();
        cy.get("#envelope-save").click();
        cy.get("#envelope-error").should("contain", "already assigned to a family");
        cy.request(`/api/person/${personId}`).its("body.Envelope").should("eq", PERSON_ENVELOPE);

        personField().clear().type("8803");
        cy.contains("button", "Update Envelopes").click();
        cy.get("#envelope-save").click();
        cy.contains("1 envelope number saved.").should("exist");
        personField().should("have.value", "8803");
        personField().clear().type(String(PERSON_ENVELOPE));
        cy.contains("button", "Update Envelopes").click();
        cy.get("#envelope-save").click();
        cy.contains("1 envelope number saved.").should("exist");
        personField().should("have.value", String(PERSON_ENVELOPE));

        const linesOf = (query) =>
            cy.downloadExport({ url: `finance/reports/envelope-numbers${query}`, encoding: "binary" }).then((response) => {
                expect(response.headers["content-type"]).to.include("application/pdf");
                return pdfText(response.body);
            });
        linesOf("").then((lines) => {
            expect(lines.join(" ")).to.not.include(String(PERSON_ENVELOPE));
        });
        linesOf("?show=people").then((lines) => {
            const text = lines.join(" ");
            expect(text).to.include(String(PERSON_ENVELOPE));
            expect(text).to.include("Ada");
        });
    });

    it("hides a person's envelope number from staff without finance access", () => {
        cy.setupPersonaSession("staff-all-but-finance");
        cy.visit(`/people/view/${personId}`);
        cy.contains(`Envelope #${PERSON_ENVELOPE}`).should("not.exist");
        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#EnvID").should("not.exist");
        cy.get("#envelope-info").should("not.exist");
    });

    it("leaves Given by and the Envelope Manager unchanged while person envelopes are off", () => {
        cy.setSystemConfig("bPersonEnvelopeNumbers", "0");
        cy.visit("/finance/envelopes");
        cy.get("#showPeople").should("not.exist");
        cy.visit(`/people/person/${personId}/edit`);
        cy.get("#EnvID").should("not.exist");
        cy.intercept("GET", `**/givers/search/${PERSON_ENVELOPE}`).as("givers");
        cy.visit("/finance/payment/new");
        cy.get("#FamilyName-ts-control").type(String(PERSON_ENVELOPE));
        cy.wait("@givers");
        cy.get(".ts-dropdown").should("not.contain", `#${PERSON_ENVELOPE}`);
        cy.setSystemConfig("bPersonEnvelopeNumbers", "1");
    });

    it("does not list a deceased person for an envelope number", () => {
        cy.request(`/people/person/${personId}/edit`).then(({ body }) => {
            const form = new DOMParser().parseFromString(String(body), "text/html").querySelector("#personEditor");
            const values = Object.fromEntries(new FormData(form).entries());
            values.PersonSubmit = "";
            values.IsDeceased = "1";
            delete values.DateDeceased;
            return cy.request({
                method: "POST",
                url: `/people/person/${personId}/edit`,
                form: true,
                body: values,
                followRedirect: false,
            });
        }).its("status").should("eq", 302);

        cy.visit("/finance/envelopes?show=people");
        cy.get(`input[name="personEnvelopes[${personId}]"]`).should("not.exist");
    });
});
