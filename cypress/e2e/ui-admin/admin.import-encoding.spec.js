describe("Import CSV encoding at the shared upload step", () => {
    const suffix = `EncTest${Date.now()}`;
    const lastName = `Côté${suffix}`;
    const groupName = `Chorale Été ${suffix}`;
    const guidance = 'This file is not a UTF-8 CSV. In Excel, choose File > Save As and pick "CSV UTF-8 (Comma delimited)", then upload it again.';

    const selectCsv = (contents) => {
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile({ contents, fileName: "import.csv", mimeType: "text/csv" }, { force: true });
        cy.get('#csv-import-form button[type="submit"]').click();
    };

    // An ASCII header first, then accented names: latin1 bytes are what Excel's Windows-1252 export writes for them.
    // No cy.intercept on this upload: it re-encodes the multipart body as UTF-8. The server message
    // only reaches #errorMessage from a non-2xx response.
    const rejectsWindows1252 = (csv) => {
        selectCsv(Cypress.Buffer.from(csv, "latin1"));
        cy.get("#statusError").should("be.visible");
        cy.get("#errorMessage").should("have.text", guidance);
        cy.get("#mapping-card").should("not.be.visible");

        // The same bytes posted the way the page posts them, to read the status the page does not show.
        cy.get("#csv-import-form").then(($form) =>
            cy.window().then((win) => {
                const body = new win.FormData();
                body.append("csvFile", new win.Blob([Cypress.Buffer.from(csv, "latin1")], { type: "text/csv" }), "import.csv");
                return win
                    .fetch(`${win.CRM?.root ?? ""}/admin/api/import/${$form.data("import-mode")}/upload`, {
                        method: "POST",
                        body,
                        headers: { "X-CSRF-Token": $form.data("csrf") },
                        credentials: "same-origin",
                    })
                    .then(async (response) => {
                        expect(response.status, "upload status").to.eq(400);
                        expect((await response.json()).message).to.eq(guidance);
                    });
            }),
        );
    };

    const utf8WithBom = (csv) => Cypress.Buffer.concat([Cypress.Buffer.from([0xef, 0xbb, 0xbf]), Cypress.Buffer.from(csv, "utf8")]);

    beforeEach(() => {
        cy.freshAdminFormLogin({ path: "/login", visible: true, timeout: 10000 });
    });

    after(() => {
        cy.makePrivateAdminAPICall("GET", "/api/groups/", null, 200).then(({ body }) => {
            body.filter(({ Name }) => Name === groupName).forEach(({ Id }) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${Id}`, null, 200);
            });
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${suffix}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
    });

    it("refuses a Windows-1252 people file and imports a UTF-8 file with a BOM", () => {
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");

        rejectsWindows1252(["FirstName,LastName", "Ann,Plain", `José,${lastName}`].join("\n"));

        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        selectCsv(utf8WithBom(["FirstName,LastName", `Renée,${lastName}`].join("\n")));
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
        cy.get('.mapping-select[data-header="FirstName"]').should("have.value", "FirstName");
        cy.get("#execute-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "1");

        cy.request(`/api/persons/search/${suffix}`).its("body").then((people) => {
            expect(people.map(({ text }) => text)).to.deep.eq([`Renée ${lastName}`]);
        });
    });

    it("refuses a Windows-1252 roster file and imports a UTF-8 roster with a BOM", () => {
        cy.intercept("POST", "**/admin/api/import/roster/preview").as("preview");
        cy.intercept("POST", "**/admin/api/import/roster/execute").as("execute");
        cy.visit("/admin/import/rosters");

        rejectsWindows1252(["Small Group,Person", "Plain Group,Ann Plain", `${groupName},Renée ${lastName}`].join("\n"));

        cy.intercept("POST", "**/admin/api/import/roster/upload").as("upload");
        selectCsv(utf8WithBom(["Small Group,Person", `${groupName},Renée ${lastName}`].join("\n")));
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
        cy.get('.mapping-select[data-header="Small Group"]').select("Group");
        cy.get('.mapping-select[data-header="Person"]').select("Person");
        cy.get("#import-group-type").select("Sunday School Class");
        cy.get("#preview-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.contains("#preview-roster-groups tr", groupName).should("be.visible");
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-memberships-added").should("have.text", "1");

        cy.makePrivateAdminAPICall("GET", "/api/groups/", null, 200).then(({ body }) => {
            const group = body.find(({ Name }) => Name === groupName);
            expect(group, groupName).to.exist;
            cy.makePrivateAdminAPICall("GET", `/api/groups/${group.Id}/members`, null, 200).then(({ body: members }) => {
                expect(members.Person2group2roleP2g2rs.map((m) => `${m.Person.FirstName} ${m.Person.LastName}`)).to.deep.eq([`Renée ${lastName}`]);
            });
        });
    });
});
