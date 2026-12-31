/// <reference types="cypress" />

import { clearStatus, resetToNoRoles, setImportId, setOwner } from "../../support/owner-fixtures";

// Admin (1) and cory.coreadmin (917) are administrators; the seed has no Owner. noperm.user (901) has no roles.
const ADMIN = 1;
const CORY = 917;
const NO_ROLES = 901;
const reset = () => {
    setOwner(0);
    clearStatus(CORY);
};

describe("Owner", () => {
    beforeEach(reset);
    after(() => {
        reset();
        resetToNoRoles(NO_ROLES);
    });

    it("makes an administrator the Owner from the user editor, then grays out their roles", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/users");
        cy.get('[data-cy="owner-card"]').should("contain", "No Owner yet");
        cy.get("#notificationCenterMenu").click();
        cy.get('[data-notification-id="choose-owner"]').should("be.visible");

        cy.visit("/admin/system/users/901/edit");
        cy.get("#makeOwner").should("not.exist");
        cy.visit(`/admin/system/users/${ADMIN}/edit`);
        cy.get("#makeOwner").click();
        cy.get(".bootbox .btn-warning").click();
        cy.get('[data-cy="owner-card"]').should("contain", "Church Admin");
        cy.get('[data-notification-id="choose-owner"]').should("not.exist");

        cy.visit(`/admin/system/users/${ADMIN}/edit`);
        cy.get('[data-cy="is-owner"]').should("be.visible");
        cy.get('[data-cy="role-card"] input[type="checkbox"]').should("be.disabled").and("be.checked");
        cy.get('[data-role="legacy-administrator"], [data-legacy]').should("not.exist");
        cy.get("#SaveButton").click();
        cy.get(".alert-danger").should("not.exist");
        cy.visit("/admin/system/users");
        cy.get('[data-cy="owner-badge"]').should("have.length", 1).closest("td").find(".badge").should("have.length", 1);
    });

    it("protects the Owner's login from other administrators, and hands over with a password", () => {
        setOwner(ADMIN);
        cy.setupPersonaSession("core-administrator");
        cy.visit("/admin/system/users");
        cy.get('[data-cy="choose-owner"]').should("not.exist");
        cy.visit(`/admin/system/user/${ADMIN}/changePassword`);
        cy.location("pathname").should("include", `/admin/system/users/${ADMIN}`);
        cy.request({ method: "DELETE", url: `/admin/api/user/${ADMIN}/`, failOnStatusCode: false }).its("status").should("eq", 403);
        cy.request({ method: "POST", url: `/admin/api/user/${ADMIN}/disableTwoFactor`, failOnStatusCode: false }).its("status").should("eq", 403);

        cy.request({ method: "POST", url: `/api/user/${ADMIN}/apikey/regen`, failOnStatusCode: false }).then(({ status, body }) => {
            expect(status).to.eq(403);
            expect(body).not.to.have.property("apiKey");
        });
        cy.request({ method: "POST", url: `/api/user/${ADMIN}/config/bEmailMailto`, body: { value: "1" }, failOnStatusCode: false }).its("status").should("eq", 403);
        cy.request({ method: "POST", url: `/api/user/${ADMIN}/setting/ui.table.size`, body: { value: "25" }, failOnStatusCode: false }).its("status").should("eq", 403);
        cy.visit(`/admin/system/users/${ADMIN}/edit`);
        cy.location("pathname").should("match", new RegExp(`/admin/system/users/${ADMIN}$`));
        cy.contains('[data-cy="user-admin-actions"] a', "Edit User").should("not.exist");
        cy.visit("/admin/system/users");
        cy.get("#user-listing-table")
            .invoke("attr", "data-csrf-token")
            .then((token) =>
                cy.request({
                    method: "POST",
                    url: `/admin/api/user/${ADMIN}/setTwoFactorRequired`,
                    headers: { "X-CSRF-Token": token },
                    body: { required: true },
                    failOnStatusCode: false,
                }),
            )
            .then(({ status, body }) => {
                expect(status).to.eq(403);
                expect(body.message).to.contain("Only the Owner");
            });

        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/owner");
        cy.get(`#chooseOwnerForm input[name="owner"][value="${CORY}"]`).check();
        cy.get("#ownerPassword").type("not-the-password");
        cy.get("#saveOwner").click();
        cy.get(".alert-danger").should("contain", "That is not your password.");
        cy.get(`#chooseOwnerForm input[value="${CORY}"]`).should("be.checked");
        cy.request({ method: "POST", url: `/admin/api/user/${ADMIN}/login/reset`, failOnStatusCode: false });
    });

    it("keeps an Owner an administrator when another administrator replaces them while inactive", () => {
        setOwner(NO_ROLES);
        cy.makePrivateAdminAPICall("POST", `/api/person/${NO_ROLES}/activate/false`, null, 200);
        cy.setupAdminSession({ forceLogin: true });
        cy.visit("/admin/system/owner");
        cy.get("#ownerPassword").should("not.exist");
        cy.get(`#chooseOwnerForm input[name="owner"][value="${CORY}"]`).check();
        cy.get("#saveOwner").click();
        cy.visit("/admin/system/users");
        cy.get('[data-cy="owner-card"]').should("contain", "Coreadmin");

        cy.makePrivateAdminAPICall("POST", `/api/person/${NO_ROLES}/activate/true`, null, 200);
        cy.visit(`/admin/system/users/${NO_ROLES}/edit`);
        cy.get('[data-cy="role-card"][data-role="administrator"] input[type="checkbox"]').should("be.checked");
        resetToNoRoles(NO_ROLES);
    });

    it("emails administrators, the Owner and the church once each when an administrator marks the Owner inactive or deceased", () => {
        const mailIds = () => cy.task("mail:list").then(({ ok, body }) => {
            expect(ok).to.equal(true);
            return body.messages;
        });
        const expectTold = (subject, before) =>
            cy.getSystemConfig("sChurchEmail").then((churchEmail) =>
                mailIds().then((messages) => {
                    const addresses = messages
                        .filter(({ ID, Subject }) => Subject === subject && !before.includes(ID))
                        .flatMap(({ To }) => To.map(({ Address }) => Address.toLowerCase()));
                    expect(addresses).to.include.members(["cory.coreadmin@example.com", churchEmail.toLowerCase()]);
                    expect(addresses).to.have.length(new Set(addresses).size);
                }),
            );
        setOwner(CORY);
        mailIds().then((messages) => {
            const before = messages.map(({ ID }) => ID);
            cy.makePrivateAdminAPICall("POST", `/api/person/${CORY}/activate/false`, null, 200);
            expectTold("The ChurchCRM Owner was marked inactive", before);
        });
        cy.makePrivateAdminAPICall("POST", `/api/person/${CORY}/activate/true`, null, 200);

        cy.setupAdminSession({ forceLogin: true });
        mailIds().then((messages) => {
            const before = messages.map(({ ID }) => ID);
            cy.visit(`/people/person/${CORY}/edit`);
            cy.get("#IsDeceased").check();
            cy.get('button[name="PersonSubmit"]').click();
            cy.location("pathname").should("include", `/people/view/${CORY}`);
            expectTold("The ChurchCRM Owner was marked deceased", before);
        });
    });

    it("keeps the Owner active when staff, or a family's status, would mark them inactive", () => {
        // Person 901 has a login and belongs to family 1.
        const OWNER = 901;
        setOwner(OWNER);
        cy.makePrivateUserAPICall("POST", `/api/person/${OWNER}/activate/false`, null, 403).its("body.message").should("contain", "Only an administrator");
        cy.makePrivateAdminAPICall("POST", "/api/family/1/activate/false", null, 200);
        cy.makePrivateAdminAPICall("GET", `/api/person/${OWNER}`, null, 200).its("body.DateDeactivated").should("not.be.ok");
        cy.makePrivateAdminAPICall("POST", "/api/family/1/activate/true", null, 200);
    });

    it("keeps the Owner's email when another administrator imports a row that matches them", () => {
        const importId = `owner-${Date.now()}`;
        const boundary = "ChurchCRMOwnerImport";
        setOwner(CORY);
        setImportId(CORY, importId);
        cy.freshAdminApiLogin();
        cy.sessionCsrfToken().then((token) => {
            const headers = { "X-CSRF-Token": token };
            cy.request({
                method: "POST",
                url: "/admin/api/import/csv/upload",
                headers: { ...headers, "Content-Type": `multipart/form-data; boundary=${boundary}` },
                body: [
                    `--${boundary}`,
                    'Content-Disposition: form-data; name="csvFile"; filename="owner.csv"',
                    "Content-Type: text/csv",
                    "",
                    `FirstName,LastName,ExternalPersonID,Email\nCory,Coreadmin,${importId},taken.over@example.test`,
                    `--${boundary}--`,
                    "",
                ].join("\r\n"),
            }).then(({ body }) => {
                const mapping = { FirstName: "FirstName", LastName: "LastName", ExternalPersonID: "ExternalPersonID", Email: "Email" };
                const send = (step, body) => cy.request({ method: "POST", url: `/admin/api/import/csv/${step}`, headers, body: { token: body.token, mapping, ...body } });
                send("preview-groups", { token: body.token });
                send("execute", { token: body.token, duplicateDecisions: { 2: CORY } })
                    .its("body.unusedValues")
                    .then((unused) => expect(JSON.stringify(unused)).to.contain("Only the Owner"));
            });
        });
        cy.makePrivateAdminAPICall("GET", `/api/person/${CORY}`, null, 200).its("body.Email").should("eq", "cory.coreadmin@example.com");
        setImportId(CORY, null);
    });
});
