/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";
import { CHILD, createHousehold, HEAD, openDirectoryListing, setDirectoryChoice, SPOUSE } from "../../../support/directory-listing";

// Mathew Campbell (2) is a seeded Member who may open the Member Portal directory.
const VIEWER = 2;
const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const AVERY = `Avery${suffix}`;
const BLAIR = `Blair${suffix}`;
const CASEY = `Casey${suffix}`;
const HOME_PHONE = "(555) 010-6600";
const BLAIR_CELL = "(555) 010-6602";
const WEDDING_HINT = "Either spouse disabling the Wedding date hides it.";
const showBoxes = () => cy.get('#person-directory-fields input[name^="show-"]');

const portalDirectoryIds = () => {
    cy.useMemberSession(VIEWER);
    return cy.request("/api/portal/directory").then(({ body }) => body.groups.flatMap((group) => group.entries).flatMap((entry) => entry.members.map((person) => person.id)));
};

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

describe("Secretary takes a person out of the directory on their behalf", () => {
    const familyIds = [];
    const ids = {};

    const asAdmin = (url, body) =>
        cy.request({ method: "POST", url, headers: { "content-type": "application/json", "x-api-key": Cypress.testEnv("admin.api.key") }, body });

    before(() => {
        inOwnCookieJar(() => {
            asAdmin("/admin/api/member-portal/directory", { listed: [1], viewers: [1], browse: true });
            asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "1" });
        });
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", homePhone: HOME_PHONE, weddingDate: "2001-06-16" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, email: `avery${suffix}@example.com` },
            { firstName: BLAIR, lastName: FAMILY, roleId: SPOUSE, birthDate: "1980-02-03", email: `blair${suffix}@example.com`, cellPhone: BLAIR_CELL },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06" },
        ]).then((household) => {
            familyIds.push(household.familyId);
            Object.assign(ids, household.ids);
        });
    });

    after(() => {
        cy.cleanupFamilies(familyIds);
        inOwnCookieJar(() => asAdmin("/admin/api/system/config/bPortalShowDirectory", { value: "0" }));
    });

    it("opens Directory Listing from the Actions menu and shows the current setting in the dialog", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.get("#person-directory-card").should("not.exist");
        cy.get("#person-directory-status").should("not.be.visible");
        openDirectoryListing();
        cy.get("#person-directory-modal-title").should("have.text", "Directory Listing");
        cy.get("#person-directory-status").should("be.visible").and("have.text", "Listed");
        cy.get("#person-directory-modal legend").should("have.text", "Show in the directory");
        // A spouse: one checkbox per detail that holds a value, each with that value; none for the family's.
        showBoxes()
            .then((boxes) => [...boxes].map((box) => box.name))
            .should("deep.eq", ["show-cellPhone", "show-email", "show-birthday", "show-wedding"]);
        showBoxes().should("be.checked").and("be.enabled");
        cy.get('label[for="person-directory-show-cellPhone"]').should("have.text", `Cell: ${BLAIR_CELL}`);
        cy.get('label[for="person-directory-show-email"]').should("have.text", `Email: blair${suffix}@example.com`);
        cy.get('label[for="person-directory-show-birthday"]').should("have.text", "Birthday: 02/03/1980");
        cy.get('label[for="person-directory-show-wedding"]').should("have.text", "Wedding date: 06/16/2001");
        cy.get("#person-directory-wedding-hint").should("have.text", WEDDING_HINT);
        cy.get("#person-directory-modal").should("contain.text", "The change is noted on the person's timeline.");
    });

    it("lets the head of household hide the family's home phone", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[AVERY]}`);
        cy.intercept("POST", `**/api/person/${ids[AVERY]}/directory`).as("saveDirectory");
        openDirectoryListing();
        showBoxes()
            .then((boxes) => [...boxes].map((box) => box.name))
            .should("deep.eq", ["show-familyAddress", "show-familyHomePhone", "show-email", "show-wedding"]);
        cy.get('label[for="person-directory-show-familyAddress"]').should("have.text", "Family's Addresses: 12 Larch Row, Springfield");
        cy.get('label[for="person-directory-show-familyHomePhone"]').should("have.text", `Family's Home Phone: ${HOME_PHONE}`);
        cy.get("#person-directory-show-familyHomePhone").uncheck();
        cy.get("#person-directory-save").click();
        // Only the changed box goes, with the family whose phone the dialog showed.
        cy.wait("@saveDirectory")
            .its("request.body")
            .should("deep.eq", { show: { familyHomePhone: false }, familyId: familyIds[0] });
        cy.get("#person-directory-status").should("have.text", "Listed; hides family home phone");
        openDirectoryListing();
        cy.get("#person-directory-show-familyHomePhone").should("not.be.checked").check();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory").its("request.body").should("deep.eq", { show: { familyHomePhone: true }, familyId: familyIds[0] });
        cy.get("#person-directory-status").should("have.text", "Listed");
    });

    it("unticks List in the directory, and the person leaves the Member Portal directory", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.intercept("POST", `**/api/person/${ids[BLAIR]}/directory`).as("saveDirectory");
        openDirectoryListing();
        cy.get("#person-directory-show-email").uncheck();
        cy.get("#person-directory-listed").should("be.checked").uncheck();
        // The details gray out and keep what was ticked, and come back with the listing.
        showBoxes().should("be.disabled");
        cy.get("#person-directory-show-email").should("not.be.checked");
        cy.get("#person-directory-show-cellPhone").should("be.checked");
        cy.get("#person-directory-listed").check();
        showBoxes().should("be.enabled");
        cy.get("#person-directory-show-email").should("not.be.checked").check();
        cy.get("#person-directory-listed").uncheck();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory").its("response.statusCode").should("eq", 200);
        cy.get("#person-directory-modal").should("not.be.visible");
        cy.get("#person-directory-status").should("have.text", "Not listed");

        cy.reload();
        cy.get("#person-directory-status").should("have.text", "Not listed");
        cy.get(".timeline-container").should("contain.text", "Directory: Not listed");
        openDirectoryListing();
        showBoxes().should("be.disabled").and("be.checked");

        portalDirectoryIds().then((listed) => {
            expect(listed).to.include(ids[AVERY]);
            expect(listed).to.not.include(ids[BLAIR]);
        });
    });

    it("lists the person again, with no warning when staff took them out", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.intercept("POST", `**/api/person/${ids[BLAIR]}/directory`).as("saveDirectory");
        openDirectoryListing();
        cy.get("#person-directory-self-opt-out").should("not.be.visible");
        cy.get("#person-directory-listed").should("not.be.checked").check();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory");
        cy.get("#person-directory-status").should("have.text", "Listed");

        portalDirectoryIds().should("include", ids[BLAIR]);
    });

    it("hides the email, birthday and wedding date when they are unticked", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.intercept("POST", `**/api/person/${ids[BLAIR]}/directory`).as("saveDirectory");
        openDirectoryListing();
        cy.get("#person-directory-show-email").uncheck();
        cy.get("#person-directory-show-birthday").uncheck();
        cy.get("#person-directory-show-wedding").uncheck();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory")
            .its("request.body")
            .should("deep.eq", { show: { email: false, birthday: false, wedding: false }, familyId: familyIds[0] });
        cy.get("#person-directory-modal").should("not.be.visible");
        cy.get("#person-directory-status").should("have.text", "Listed; hides email, birthday, wedding date");
        openDirectoryListing();
        cy.get("#person-directory-show-email").should("not.be.checked").check();
        cy.get("#person-directory-show-birthday").should("not.be.checked").check();
        cy.get("#person-directory-show-wedding").should("not.be.checked").check();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory");
        cy.get("#person-directory-status").should("have.text", "Listed");
    });

    it("drops the edits of a dialog closed without saving", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.intercept("POST", `**/api/person/${ids[BLAIR]}/directory`).as("saveDirectory");
        openDirectoryListing();
        cy.get("#person-directory-show-email").uncheck();
        cy.get("#person-directory-listed").uncheck();
        cy.contains("#person-directory-modal .btn", "Cancel").click();
        cy.get("#person-directory-modal").should("not.be.visible");
        openDirectoryListing();
        cy.get("#person-directory-listed").should("be.checked");
        showBoxes().should("be.checked").and("be.enabled");
        cy.get("#person-directory-show-cellPhone").uncheck();
        cy.get("#person-directory-modal").trigger("keydown", { key: "Escape" });
        cy.get("#person-directory-modal").should("not.be.visible");
        openDirectoryListing();
        showBoxes().should("be.checked").and("be.enabled");
        // Saving another detail sends only that one: none of what was cancelled goes or is stored.
        cy.get("#person-directory-show-birthday").uncheck();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory").its("request.body").should("deep.eq", { show: { birthday: false } });
        cy.get("#person-directory-status").should("have.text", "Listed; hides birthday");
        portalDirectoryIds().should("include", ids[BLAIR]);
        setDirectoryChoice(ids[BLAIR], { show: { birthday: true } });
    });

    it("keeps a choice made after the dialog opened, the person's own leaving included", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.intercept("POST", `**/api/person/${ids[BLAIR]}/directory`).as("saveDirectory");
        openDirectoryListing();
        cy.get("#person-directory-listed").should("be.checked");
        // Meanwhile Blair leaves the directory and hides their email.
        setDirectoryChoice(ids[BLAIR], { listed: false, show: { email: false } });
        cy.get("#person-directory-show-birthday").uncheck();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory").then(({ request, response }) => {
            expect(request.body).to.deep.eq({ show: { birthday: false } });
            expect(response.body.directory.listed).to.eq(false);
        });
        cy.get("#person-directory-status").should("have.text", "Not listed; hides email, birthday");
        // The dialog now shows what is saved.
        openDirectoryListing();
        cy.get("#person-directory-listed").should("not.be.checked");
        cy.get("#person-directory-show-email").should("not.be.checked").and("be.disabled");
        cy.get("#person-directory-show-birthday").should("not.be.checked");
        cy.get("#person-directory-show-cellPhone").should("be.checked");
        cy.get("#person-directory-modal .btn-close").click();
        setDirectoryChoice(ids[BLAIR], { listed: true, show: { email: true, birthday: true } });
    });

    it("refuses the family's details once the person is no longer the head of that household", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[AVERY]}`);
        cy.intercept("POST", `**/api/person/${ids[AVERY]}/directory`).as("saveDirectory");
        openDirectoryListing();
        // Meanwhile Avery stops being the head of household.
        inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", `/api/person/${ids[AVERY]}/role/${SPOUSE}`, null, 200));
        cy.get("#person-directory-show-familyAddress").uncheck();
        cy.get("#person-directory-save").click();
        cy.wait("@saveDirectory").its("response.statusCode").should("eq", 409);
        cy.contains("#crm-toasts", "Only the head of household can hide the family's addresses and home phone, and this person is not its head now.").should("be.visible");
        cy.get("#person-directory-modal").should("be.visible");
        cy.get("#person-directory-status").should("have.text", "Listed");
        inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", `/api/person/${ids[AVERY]}/role/${HEAD}`, null, 200));
    });

    it("offers a child's birthday but not the family's wedding date", () => {
        cy.setupAdminSession();
        cy.visit(`/people/view/${ids[CASEY]}`);
        openDirectoryListing();
        cy.get("#person-directory-show-birthday").should("be.checked");
        cy.get('label[for="person-directory-show-birthday"]').should("have.text", "Birthday: 05/06/2012");
        cy.get("#person-directory-show-cellPhone").should("not.exist");
        cy.get("#person-directory-show-familyHomePhone").should("not.exist");
        cy.get("#person-directory-show-wedding").should("not.exist");
        cy.get("#person-directory-wedding-hint").should("not.exist");
    });

    it("shows no Directory Listing action to staff who cannot edit records", () => {
        cy.setupPersonaSession("notes-only-staff");
        cy.visit(`/people/view/${ids[BLAIR]}`);
        cy.get("#person-actions-dropdown").click();
        cy.get("#person-directory-edit").should("not.exist");
        cy.get("#person-directory-modal").should("not.exist");
    });
});
