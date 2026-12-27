import {
    assignSystemAdministratorWithNotes,
    removeSystemAdministratorWithNotes,
} from "../../../../support/rbac-fixtures";

describe("Administrator with Notes and no sensitive read or export grants", () => {
    let legacyNote;
    let ownNote;

    before(() => {
        assignSystemAdministratorWithNotes();
        cy.makePrivateAdminAPICall("POST", "/api/family/2/note", { text: "Legacy administrator private note", private: true }, 201)
            .then(({ body }) => { legacyNote = body.note.id; });
        cy.makePrivateNoPermAPICall("POST", "/api/family/2/note", { text: "System administrator private note", private: true }, 201)
            .then(({ body }) => { ownNote = body.note.id; });
    });

    after(() => {
        if (legacyNote !== undefined) {
            cy.makePrivateAdminAPICall("DELETE", `/api/note/${legacyNote}`, null, 200);
        }
        if (ownNote !== undefined) {
            cy.makePrivateAdminAPICall("DELETE", `/api/note/${ownNote}`, null, 200);
        }
        removeSystemAdministratorWithNotes();
    });

    it("retains system administration while refusing bulk export and the whole email log", () => {
        cy.makePrivateNoPermAPICall("GET", "/admin/api/user/901/permissions", null, 200);
        cy.makePrivateNoPermAPICall("GET", "/admin/api/database/people/export/chmeetings", null, 403);
        cy.makePrivateNoPermAPICall("GET", "/api/email/log", null, 403);
        cy.setupPersonaApiSession("zero-permission-staff");
        cy.request("/people/reports/birthdays?month=7").its("body").should("include", "reportResults").and("not.include", "downloadCsv");
        cy.request({ url: "/people/reports/birthdays/csv?month=7", failOnStatusCode: false }).its("status").should("eq", 403);
        for (const url of ["/admin/export/csv", "/admin/email/log"]) {
            cy.request({ url, followRedirect: false }).its("headers.location").should("include", "/v2/access-denied");
        }
        cy.request({ method: "POST", url: "/admin/export/csv", form: true, body: { Format: "Default" }, followRedirect: false })
            .its("headers.location").should("include", "/v2/access-denied");
    });

    it("reads its own private note and cannot read or modify another author's", () => {
        cy.makePrivateNoPermAPICall("GET", `/api/note/${legacyNote}`, null, 404);
        cy.makePrivateNoPermAPICall("PUT", `/api/note/${legacyNote}`, { text: "Unauthorized" }, 403);
        cy.makePrivateNoPermAPICall("DELETE", `/api/note/${legacyNote}`, null, 403);
        cy.makePrivateNoPermAPICall("GET", `/api/note/${ownNote}`, null, 200)
            .its("body.note.text").should("include", "System administrator private note");
        cy.makePrivateAdminAPICall("GET", `/api/note/${ownNote}`, null, 200)
            .its("body.note.text").should("include", "System administrator private note");
    });
});
