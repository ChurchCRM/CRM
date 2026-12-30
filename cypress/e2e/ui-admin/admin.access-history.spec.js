/// <reference types="cypress" />

import { setOwner } from "../../support/owner-fixtures";
import { saveEditorRoles } from "../../support/user-access";

const OWNER = 1;
const CORY = 917;
const TARGET = 901;
const HISTORY = "/admin/system/access/history";
const NOTE_TEXT = "Confidential pastoral note for access history";
const PRIVATE_READ = 'tr[data-action="notes.private.read"]';
const ROLE_ASSIGNED = 'tr[data-action="role.assigned"]';

describe("An administrator reviews access history", () => {
    let noteId;
    let startedAt;

    before(() => {
        setOwner(OWNER);
        saveEditorRoles(TARGET, []);
        cy.then(() => {
            startedAt = Date.now();
        });
        cy.setupPersonaSession("core-administrator", { forceLogin: true });
        cy.visit(`/admin/system/users/${TARGET}/edit`);
        cy.get('[data-cy="role-card"][data-role="office-staff"]').click();
        cy.get("#SaveButton").click();
        cy.location("pathname").should("match", /\/admin\/system\/users$/);

        cy.makePrivatePlainAuthAPICall("POST", "/api/person/2/note", { text: NOTE_TEXT, private: true }, 201).then(({ body }) => {
            noteId = body.note.id;
            cy.makePrivateAdminAPICall("GET", `/api/note/${noteId}`, null, 200);
        });
    });

    after(() => {
        cy.then(() => {
            if (noteId !== undefined) {
                cy.makePrivateAdminAPICall("DELETE", `/api/note/${noteId}`, null, 200);
            }
        });
        saveEditorRoles(TARGET, []);
        setOwner(0);
    });

    const recentTime = () =>
        cy.get("time").should(($time) => {
            expect($time.text()).to.match(/\d{2}\/\d{2}\/\d{4} \d{1,2}:\d{2} [ap]m/);
            expect(Date.parse($time.attr("datetime"))).to.be.within(startedAt - 1000, Date.now());
        });

    it("finds who assigned a role and who read a private note, then filters both ways", () => {
        cy.setupPersonaSession("core-administrator", { forceLogin: true });
        cy.visit("/admin/system/access");
        cy.contains('a[href$="/admin/system/access/history"]', "Access History").click();

        cy.get("[data-cy=access-history] tbody tr").first().should("have.attr", "data-action", "notes.private.read");
        cy.get(PRIVATE_READ).first().within(() => {
            cy.get("[data-cy=history-actor]").should("have.text", "Church Admin");
            cy.get("[data-cy=history-subject]").should("have.text", "—");
            cy.contains("td", "Read a private note").should(($cell) => {
                expect($cell.text().trim()).to.eq("Read a private note");
            });
            recentTime();
        });
        cy.get("[data-cy=access-history]").should("not.contain", NOTE_TEXT);
        cy.get(ROLE_ASSIGNED).first().within(() => {
            cy.get("[data-cy=history-actor]").should("have.text", "Cory Coreadmin");
            cy.get("[data-cy=history-subject]").should("have.text", "Alice Noperm");
            cy.contains("td", "Assigned a role").should("contain", "Office Staff");
            recentTime();
        });

        cy.get("#history-action").select("notes.private.read");
        cy.contains("button", "Filter").click();
        cy.get("[data-cy=access-history] tbody tr").each(($row) => {
            expect($row.attr("data-action")).to.eq("notes.private.read");
        });

        cy.get("#history-action").select("");
        cy.get("#history-actor").select(String(CORY));
        cy.contains("button", "Filter").click();
        cy.get(ROLE_ASSIGNED).should("exist");
        cy.get("[data-cy=history-actor]").each(($actor) => {
            expect($actor.text()).to.eq("Cory Coreadmin");
        });
    });

    it("shows the Owner the note number in the audit entry", () => {
        cy.setupAdminSession({ forceLogin: true });
        cy.visit(HISTORY);
        cy.get(PRIVATE_READ).first().should("contain", `Note #${noteId}`).and("not.contain", NOTE_TEXT);
    });
});
