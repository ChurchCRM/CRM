// The "Imported from CSV" timeline note reads in each reader's language, whatever
// language the importing administrator used.
describe("CSV import timeline note language", () => {
    const surname = `NoteLanguage${Date.now()}`;
    const setAdminLanguage = (value) => cy.makePrivateAdminAPICall("POST", "/api/user/1/setting/ui.locale", { value }, 200);
    const importNote = (personId) =>
        cy
            .makePrivateAdminAPICall("GET", `/api/timeline/person/${personId}`, null, 200)
            .its("body.timeline")
            .then((timeline) => timeline.filter(({ type }) => type === "create").map(({ text }) => text));

    function importPeople(csrf) {
        const boundary = "ChurchCRMNoteLanguageBoundary";
        const csv = `FirstName,LastName\nCamille,${surname}`;
        return cy
            .request({
                method: "POST",
                url: "/admin/api/import/csv/upload",
                headers: { "X-CSRF-Token": csrf, "Content-Type": `multipart/form-data; boundary=${boundary}` },
                body: [
                    `--${boundary}`,
                    'Content-Disposition: form-data; name="csvFile"; filename="people.csv"',
                    "Content-Type: text/csv",
                    "",
                    csv,
                    `--${boundary}--`,
                    "",
                ].join("\r\n"),
            })
            .its("body.token")
            .then((token) => {
                const request = { token, mapping: { FirstName: "FirstName", LastName: "LastName" } };
                const post = (path) => cy.request({ method: "POST", url: `/admin/api/import/${path}`, headers: { "X-CSRF-Token": csrf }, body: request });
                post("csv/preview-groups");
                post("csv/execute").its("body.imported").should("eq", 1);
            });
    }

    after(() => {
        setAdminLanguage("");
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
    });

    it("stores the note once and shows it in English and in French", () => {
        setAdminLanguage("fr_FR");
        cy.freshAdminFormLogin({ timeout: 10000 });
        cy.sessionCsrfToken().then(importPeople);

        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            expect(body).to.have.length(1);
            const personId = body[0].objid;

            setAdminLanguage("");
            importNote(personId).should("deep.eq", ["Imported from CSV"]);

            setAdminLanguage("fr_FR");
            importNote(personId).should("deep.eq", ["Importé depuis CSV"]);
        });
    });
});
