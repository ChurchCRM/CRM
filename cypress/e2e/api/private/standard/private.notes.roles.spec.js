/// <reference types="cypress" />

import { saveEditorRoles, setLegacySwitches } from "../../../../support/user-access";

const LOGIN = 901; // noperm.user: no switches and no roles in the seed
const HIDDEN = "Only its readers see this";

// What each login may do with notes it did not write, and with its own.
const NOTHING = { read: false, write: false, deleteShared: false, readPrivate: false };
const ACCESS = [
    { login: "no role", roles: [], ...NOTHING },
    { login: "Office Staff", roles: ["office-staff"], ...NOTHING },
    { login: "Finance Manager", roles: ["finance-manager"], ...NOTHING },
    { login: "Church Administrator", roles: ["administrator"], ...NOTHING },
    { login: "Pastor", roles: ["pastor"], ...NOTHING, read: true, write: true },
    { login: "Church Administrator and Pastor", roles: ["administrator", "pastor"], ...NOTHING, read: true, write: true, deleteShared: true },
    { login: "the old Notes switch", switches: { notes: true }, ...NOTHING, read: true, write: true },
    { login: "the old Admin switch", switches: { admin: true }, read: true, write: true, deleteShared: true, readPrivate: true },
];

describe("API Notes: what each role and old switch may do", () => {
    const noteIds = [];
    const asLogin = (...args) => cy.makePrivateNoPermAPICall(...args);
    const createAsStaff = (isPrivate) =>
        cy.makePrivateUserAPICall("POST", "/api/person/2/note", { text: `<p>${HIDDEN}</p>`, private: isPrivate }, 201).then(({ body }) => {
            noteIds.push(body.note.id);
            return body.note.id;
        });

    afterEach(() => {
        cy.then(() => cy.cleanupNotes(noteIds.splice(0)));
        saveEditorRoles(LOGIN, []);
    });

    for (const { login, roles = [], switches, read, write, deleteShared, readPrivate } of ACCESS) {
        it(`${login}`, () => {
            saveEditorRoles(LOGIN, roles);
            if (switches) setLegacySwitches(LOGIN, switches);
            const allowed = (yes, status = 200) => (yes ? status : 403);
            // A reader who may not see the note is told it does not exist.
            const hidden = (yes) => (!read ? 403 : yes ? 200 : 404);

            asLogin("POST", "/api/person/2/note", { text: "<p>Mine</p>", private: true }, allowed(write, 201)).then(({ body }) => {
                if (!write) return;
                asLogin("PUT", `/api/note/${body.note.id}`, { text: "<p>Mine, shared</p>", private: false }, 200);
                asLogin("DELETE", `/api/note/${body.note.id}`, null, 200);
            });

            createAsStaff(false).then((id) => {
                asLogin("GET", `/api/note/${id}`, null, allowed(read));
                asLogin("GET", "/api/timeline/person/2", null, 200).then(({ body }) => {
                    expect(JSON.stringify(body).includes(HIDDEN), "shared note on the timeline").to.eq(read);
                });
                asLogin("PUT", `/api/note/${id}`, { text: "<p>Edited</p>", private: false }, allowed(write));
                asLogin("PUT", `/api/note/${id}`, { text: "<p>Edited</p>", private: true }, 403);
                asLogin("DELETE", `/api/note/${id}`, null, allowed(deleteShared));
            });

            createAsStaff(true).then((id) => {
                asLogin("GET", `/api/note/${id}`, null, hidden(readPrivate));
                asLogin("GET", "/api/timeline/person/2", null, 200).then(({ body }) => {
                    expect(JSON.stringify(body).includes(HIDDEN), "private note on the timeline").to.eq(readPrivate);
                });
                asLogin("PUT", `/api/note/${id}`, { text: "<p>Edited</p>", private: true }, hidden(readPrivate));
                asLogin("PUT", `/api/note/${id}`, { text: "<p>Edited</p>", private: false }, readPrivate ? 403 : hidden(false));
                asLogin("DELETE", `/api/note/${id}`, null, hidden(readPrivate));
            });
        });
    }
});
