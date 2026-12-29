/// <reference types="cypress" />

import { inOwnCookieJar } from "../../../support/cookie-jar";
import { CHILD, createHousehold, HEAD, openDirectoryListing, SPOUSE, setDirectoryChoice } from "../../../support/directory-listing";

// Mathew Campbell (2) is a seeded Member who may open the Member Portal directory.
const VIEWER = 2;
const suffix = Cypress._.random(1e5, 1e6);
const FAMILY = `Quillon${suffix}`;
const AVERY = `Avery${suffix}`;
const CASEY = `Casey${suffix}`;
const SETTINGS = ["bPortalShowDirectory", "bAllowLoginAsPerson", "bLoginAsPersonCanWrite"];
const HOME_PHONE = "(555) 010-7700";
const AVERY_CELL = "(555) 010-7701";
const WEDDING_HINT = "Either spouse disabling the Wedding date hides it.";
const showBoxes = () => cy.get('#portal-directory-fields input[name^="show-"]');
const boxNames = () => showBoxes().then((boxes) => [...boxes].map((box) => box.name));

const setSetting = (name, value) => inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", `/admin/api/system/config/${name}`, { value }, 200));

const portalDirectoryIds = () => {
    cy.useMemberSession(VIEWER);
    return cy.request("/api/portal/directory").then(({ body }) => body.groups.flatMap((group) => group.entries).flatMap((entry) => entry.members.map((person) => person.id)));
};

const chooseInPortal = (listed) => {
    cy.intercept("POST", "**/api/portal/me/directory").as("saveDirectory");
    cy.visit("/portal/profile");
    cy.get("#portal-profile-directory-link").click();
    cy.location("pathname").should("match", /\/portal\/profile\/directory$/);
    if (listed) {
        cy.get("#portal-directory-listed").check();
    } else {
        cy.get("#portal-directory-listed").uncheck();
    }
    cy.get("#portal-directory-save").click();
    cy.wait("@saveDirectory").its("response.statusCode").should("eq", 200);
};

/** The member leaves the directory in the Member Portal, in a cookie jar of their own. */
const leaveInPortal = (memberId) =>
    inOwnCookieJar(() => {
        cy.useMemberSession(memberId);
        cy.request("/portal/profile/directory").then(({ body }) =>
            cy
                .request({
                    method: "POST",
                    url: "/api/portal/me/directory",
                    headers: { "content-type": "application/json", "X-CSRF-Token": body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1] },
                    body: { listed: false },
                })
                .its("status")
                .should("eq", 200),
        );
    });

const SELF_OPT_OUT = /chose on [A-Z][a-z]+ \d{1,2}, \d{4} not to be listed/;

before(() => {
    cy.rememberTestEnv(["admin.api.key"]);
});

describe("Member chooses whether they are in the church directory", () => {
    const familyIds = [];
    const saved = {};
    let memberId;
    let childId;

    before(() => {
        SETTINGS.forEach((name) => {
            cy.getSystemConfig(name).then((value) => {
                saved[name] = value;
            });
        });
        inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", "/admin/api/member-portal/directory", { listed: [1], viewers: [1], browse: true }, 200));
        setSetting("bPortalShowDirectory", "1");
        createHousehold({ name: FAMILY, address1: "12 Larch Row", city: "Springfield", homePhone: HOME_PHONE, weddingDate: "2001-06-16" }, [
            { firstName: AVERY, lastName: FAMILY, roleId: HEAD, birthDate: "1975-03-14", email: `avery${suffix}@example.com`, cellPhone: AVERY_CELL },
            { firstName: CASEY, lastName: FAMILY, roleId: CHILD, birthDate: "2012-05-06", email: `casey${suffix}@example.com` },
        ]).then((household) => {
            familyIds.push(household.familyId);
            memberId = household.ids[AVERY];
            childId = household.ids[CASEY];
        });
    });

    after(() => {
        Object.entries(saved).forEach(([name, value]) => cy.restoreSystemConfig(name, value));
        cy.cleanupFamilies(familyIds);
    });

    it("leaves the directory from Profile, and staff see that they chose it", () => {
        portalDirectoryIds().should("include", memberId);

        cy.useMemberSession(memberId);
        cy.visit("/portal/profile");
        cy.get("#portal-profile-directory-summary").should("contain.text", "Listed");
        chooseInPortal(false);
        cy.get("#portal-toasts").should("contain.text", "Your directory choice has been saved.");
        cy.get("#portal-directory-summary").should("not.exist");
        cy.get("@saveDirectory").its("response.body.directory.summary").should("eq", "Not listed");
        cy.reload();
        cy.get("#portal-directory-listed").should("not.be.checked");
        // Not listed: the details are grayed out and keep what was chosen.
        showBoxes().should("be.disabled").and("be.checked");

        portalDirectoryIds().should("not.include", memberId);

        cy.setupAdminSession();
        cy.visit(`/people/view/${memberId}`);
        cy.get("#person-directory-status").should("have.text", "Not listed");
        cy.get(".timeline-container").should("contain.text", "Directory (via the Member Portal): Not listed");
        openDirectoryListing();
        cy.get("#person-directory-self-opt-out")
            .should("be.visible")
            .invoke("text")
            .should("match", SELF_OPT_OUT);
    });

    it("joins the directory again", () => {
        cy.useMemberSession(memberId);
        chooseInPortal(true);
        cy.get("@saveDirectory").its("response.body.directory.listed").should("eq", true);
        portalDirectoryIds().should("include", memberId);
    });

    it("keeps warning staff that the member left after staff change only a detail", () => {
        cy.setupAdminSession();
        cy.intercept("POST", `**/api/person/${memberId}/directory`).as("staffSave");
        cy.visit(`/people/view/${memberId}`);
        openDirectoryListing();
        cy.get("#person-directory-self-opt-out").should("not.be.visible");
        leaveInPortal(memberId);
        cy.get("#person-directory-show-cellPhone").uncheck();
        cy.get("#person-directory-save").click();
        cy.wait("@staffSave").then(({ request, response }) => {
            expect(request.body).to.deep.eq({ show: { cellPhone: false } });
            expect(response.body.directory.summary).to.eq("Not listed; hides cell phone");
        });
        openDirectoryListing();
        cy.get("#person-directory-self-opt-out").should("be.visible").invoke("text").should("match", SELF_OPT_OUT);

        cy.reload();
        openDirectoryListing();
        cy.get("#person-directory-self-opt-out").should("be.visible").invoke("text").should("match", SELF_OPT_OUT);
        cy.get("#person-directory-listed").check();
        cy.get("#person-directory-show-cellPhone").check();
        cy.get("#person-directory-save").click();
        cy.wait("@staffSave").its("response.body.directory.summary").should("eq", "Listed");
        openDirectoryListing();
        cy.get("#person-directory-self-opt-out").should("not.be.visible");
    });

    it("grays out the details while they are not listed, and keeps what they ticked", () => {
        cy.useMemberSession(memberId);
        cy.visit("/portal/profile/directory");
        showBoxes().should("be.enabled");
        cy.get("#portal-directory-show-cellPhone").uncheck();
        cy.get("#portal-directory-listed").uncheck();
        showBoxes().should("be.disabled");
        cy.get("#portal-directory-show-cellPhone").should("not.be.checked");
        cy.get("#portal-directory-show-email").should("be.checked");
        cy.get("#portal-directory-listed").check();
        showBoxes().should("be.enabled");
        cy.get("#portal-directory-show-cellPhone").should("not.be.checked");
    });

    it("lists each detail with its value, and lets the head of household hide the family's home phone", () => {
        cy.useMemberSession(memberId);
        cy.intercept("POST", "**/api/portal/me/directory").as("saveDirectory");
        cy.visit("/portal/profile/directory");
        cy.get("legend").should("contain.text", "Show in the directory");
        cy.get("#portal-directory-show-hint").should("not.exist");
        boxNames().should("deep.eq", ["show-familyAddress", "show-familyHomePhone", "show-cellPhone", "show-email", "show-birthday", "show-wedding"]);
        showBoxes().should("be.checked");
        cy.get('label[for="portal-directory-show-familyAddress"] > span').should("have.text", "My Family's Addresses: 12 Larch Row, Springfield");
        cy.get('label[for="portal-directory-show-familyHomePhone"] > span').should("have.text", `My Family's Home Phone: ${HOME_PHONE}`);
        cy.get('label[for="portal-directory-show-cellPhone"] > span').should("have.text", `Cell: ${AVERY_CELL}`);
        cy.get("#portal-directory-show-familyHomePhone").uncheck();
        cy.get("#portal-directory-save").click();
        // Only the changed box goes, with the family whose phone the page showed.
        cy.wait("@saveDirectory").then(({ request, response }) => {
            expect(request.body).to.deep.eq({ show: { familyHomePhone: false }, familyId: familyIds[0] });
            expect(response.body.directory.summary).to.eq("Listed; hides family home phone");
        });
        cy.get("#portal-toasts").should("contain.text", "Your directory choice has been saved.");
        cy.reload();
        cy.get("#portal-directory-show-familyHomePhone").should("not.be.checked").check();
        cy.get("#portal-directory-save").click();
        cy.wait("@saveDirectory").its("response.body.directory.summary").should("eq", "Listed");
    });

    it("hides their birthday and the family's wedding date as head of household", () => {
        cy.useMemberSession(memberId);
        cy.intercept("POST", "**/api/portal/me/directory").as("saveDirectory");
        cy.visit("/portal/profile/directory");
        cy.get("#portal-directory-wedding-hint").should("have.text", WEDDING_HINT);
        cy.get("#portal-directory-show-birthday").uncheck();
        cy.get("#portal-directory-show-wedding").uncheck();
        cy.get("#portal-directory-save").click();
        // The wedding date goes with the family the page showed.
        cy.wait("@saveDirectory").then(({ request, response }) => {
            expect(request.body).to.deep.eq({ show: { birthday: false, wedding: false }, familyId: familyIds[0] });
            expect(response.body.directory.summary).to.eq("Listed; hides birthday, wedding date");
        });
        cy.reload();
        cy.get("#portal-directory-show-birthday").should("not.be.checked").check();
        cy.get("#portal-directory-show-wedding").should("not.be.checked").check();
        cy.get("#portal-directory-save").click();
        cy.wait("@saveDirectory").its("response.body.directory.summary").should("eq", "Listed");
    });

    it("keeps a choice staff made after the page opened", () => {
        cy.useMemberSession(memberId);
        cy.intercept("POST", "**/api/portal/me/directory").as("saveDirectory");
        cy.visit("/portal/profile/directory");
        cy.get("#portal-directory-show-cellPhone").should("be.checked");
        // Meanwhile staff hide the member's cell phone on the person page.
        setDirectoryChoice(memberId, { show: { cellPhone: false } });
        cy.get("#portal-directory-show-birthday").uncheck();
        cy.get("#portal-directory-save").click();
        cy.wait("@saveDirectory").then(({ request, response }) => {
            expect(request.body).to.deep.eq({ show: { birthday: false } });
            expect(response.body.directory.summary).to.eq("Listed; hides cell phone, birthday");
        });
        // The page now shows what is saved.
        cy.get("#portal-directory-show-cellPhone").should("not.be.checked");
        cy.get("#portal-directory-show-birthday").should("not.be.checked");
        setDirectoryChoice(memberId, { show: { cellPhone: true, birthday: true } });
    });

    it("refuses the family's details once the member is no longer the head of household", () => {
        cy.useMemberSession(memberId);
        cy.intercept("POST", "**/api/portal/me/directory").as("saveDirectory");
        cy.visit("/portal/profile/directory");
        // Meanwhile staff make the member a spouse.
        inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", `/api/person/${memberId}/role/${SPOUSE}`, null, 200));
        cy.get("#portal-directory-show-familyAddress").uncheck();
        cy.get("#portal-directory-save").click();
        cy.wait("@saveDirectory").its("response.statusCode").should("eq", 409);
        cy.get("#portal-toasts").should("contain.text", "you are not the head of your family now");
        inOwnCookieJar(() => cy.makePrivateAdminAPICall("POST", `/api/person/${memberId}/role/${HEAD}`, null, 200));
    });

    it("offers a child their birthday but not the family's wedding date", () => {
        cy.useMemberSession(childId);
        cy.visit("/portal/profile/directory");
        boxNames().should("deep.eq", ["show-email", "show-birthday"]);
        cy.get('label[for="portal-directory-show-email"] > span').should("have.text", `Email: casey${suffix}@example.com`);
        cy.get("#portal-directory-show-birthday").should("be.checked");
        cy.get("#portal-directory-show-wedding").should("not.exist");
        cy.get("#portal-directory-wedding-hint").should("not.exist");
    });

    it("keeps the choice while the Member Portal directory is switched off, for the printed directory", () => {
        setSetting("bPortalShowDirectory", "0");
        cy.useMemberSession(memberId);
        chooseInPortal(false);
        cy.get("@saveDirectory").its("response.body.directory.listed").should("eq", false);
        chooseInPortal(true);
        setSetting("bPortalShowDirectory", "1");
    });

    it("opens for a staff member's own record in the portal", () => {
        cy.setupAdminSession();
        cy.visit("/portal/profile/directory");
        cy.get("#portal-directory-listed").should("be.checked");
        cy.get("#portal-directory-save").should("be.visible");
    });

    it("refuses the change during Login as Person, even where Login as Person may make changes", () => {
        setSetting("bAllowLoginAsPerson", "1");
        setSetting("bLoginAsPersonCanWrite", "1");
        cy.setupAdminSession();
        cy.request(`/people/view/${VIEWER}`).then(({ body }) =>
            cy.request({
                method: "POST",
                url: `/admin/api/person/${VIEWER}/login-as-person`,
                headers: { "X-CSRF-Token": body.match(/data-csrf-token="([^"]+)"/)[1] },
                body: {},
            }),
        );
        cy.request("/portal/profile/directory").then(({ body }) => {
            const token = body.match(/name="csrf_token"\s+value="([a-f0-9]+)"/i)[1];
            cy.request({
                method: "POST",
                url: "/api/portal/me/directory",
                headers: { "X-CSRF-Token": token },
                body: { listed: false },
                failOnStatusCode: false,
            }).then(({ status, body: answer }) => {
                expect(status).to.eq(403);
                expect(answer.message).to.eq("Only the member can change their directory listing here. Use the person page instead.");
            });
            cy.request({ method: "POST", url: "/portal/login-as-person/stop", form: true, body: { csrf_token: token }, followRedirect: false });
        });
        portalDirectoryIds().should("include", VIEWER);
    });
});
