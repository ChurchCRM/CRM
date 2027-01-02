import { checkImportLayout } from "../../support/import-layout";

describe("Review likely duplicates in a people import", () => {
    const surname = `DuplicateImport${Date.now()}`;
    const externalId = `${surname}-01`;
    const header = "FirstName,LastName,ExternalPersonID,Email,MobilePhone,FamilyID,City";

    const groupIds = [];
    const upload = (rows, columns = header) => {
        cy.get("#csvFile").selectFile({
            contents: Cypress.Buffer.from([columns, ...rows].join("\n")),
            fileName: "people.csv",
            mimeType: "text/csv",
        }, { force: true });
        cy.get("#csv-import-form button[type=submit]").click();
        cy.wait("@upload").its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
    };

    const importWithoutReview = (rows) => {
        upload(rows);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#restart-import-summary").click();
    };
    const peopleNamed = (firstNames) =>
        cy.request(`/api/persons/search/${surname}`).its("body").then((people) =>
            people.filter(({ text }) => firstNames.some((name) => text.startsWith(`${name} `))).map(({ objid }) => objid),
        );

    afterEach(() => {
        groupIds.splice(0).forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/groups/${id}`, null, 200));
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${surname}`, null, 200).then(({ body }) => {
            const families = new Set();
            const people = body.map(({ objid }) => objid);
            for (const id of people) {
                cy.makePrivateAdminAPICall("GET", `/api/person/${id}`, null, 200).then(({ body: person }) => {
                    if (person.FamId > 0) families.add(person.FamId);
                });
            }
            cy.then(() => {
                cy.cleanupFamilies([...families]);
                cy.cleanupPeople(people);
            });
        });
    });

    beforeEach(() => {
        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
    });

    it("keeps a reused person's details and adds a new member to their family", () => {
        let originalFamilyId;
        upload([
            `Robin,${surname},,robin@example.com,212-555-0101,old,Townsville`,
            `Morgan,${surname},,,(212) 555-0100,old,Townsville`,
            `Jamie,${surname},${externalId},,,old,Townsville`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "3");
        cy.request(`/api/persons/search/${surname}`).its("body").then((people) => {
            const robin = people.find(({ text }) => text.includes("Robin"));
            cy.request(`/api/person/${robin.objid}`).its("body.FamId").then((familyId) => {
                expect(familyId).to.be.greaterThan(0);
                originalFamilyId = familyId;
            });
        });
        cy.get("#restart-import-summary").click();

        upload([
            `Avery,${surname},,robin@example.com,,reused,Springfield`,
            `Robin,${surname},,ROBIN@example.com,212-555-0199,reused,Springfield`,
            `Morgan,${surname},,,212-555-0100,new,Springfield`,
            `James,${surname},${externalId},,,,Springfield`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").then(({ request, response }) => {
            expect(response.statusCode).to.eq(200);
            expect(response.body.duplicates.map(({ line }) => line)).to.deep.eq([3, 4, 5]);
            cy.request({
                method: "POST",
                url: "/admin/api/import/csv/execute",
                body: request.body,
                headers: { "X-CSRF-Token": request.headers["x-csrf-token"] },
                failOnStatusCode: false,
            }).its("status").should("eq", 400);
        });
        cy.get("#duplicate-review-rows tr").should("have.length", 3);
        // Each match says what matched, in the file's own spelling.
        cy.get("#duplicate-review-rows tr").eq(0).should("contain.text", "Same email address: ROBIN@example.com");
        cy.get("#duplicate-review-rows tr").eq(1).should("contain.text", "Same phone number: 212-555-0100");
        cy.get("#duplicate-review-rows tr").eq(2).should("contain.text", `Same External Person ID: ${externalId}`);
        cy.get("#duplicate-review").should("contain.text", "Use existing record keeps the person’s details unchanged.");
        cy.get("#duplicate-update-warning")
            .should("be.visible")
            .and("contain.text", "puts back the details it changed on existing people");
        cy.get("#execute-group-import").should("be.disabled");
        checkImportLayout("#group-preview-card", "#duplicate-review", "#accept-duplicate-recommendations");
        cy.request(`/api/persons/search/${surname}`).its("body").should("have.length", 3);

        cy.get("#accept-duplicate-recommendations").click();
        cy.get('#duplicate-review-rows select[data-line="3"]').find(":selected").should("contain.text", "Use existing record");
        cy.get('#duplicate-review-rows select[data-line="4"]').select("Keep Both");
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");
        cy.get("#summary-updated").should("have.text", "1");
        cy.get("#summary-families").should("have.text", "1");
        cy.get("#summary-duplicates-found").should("have.text", "3");
        cy.get("#summary-duplicates-existing").should("have.text", "2");
        cy.get("#summary-duplicates-kept").should("have.text", "1");

        cy.request(`/api/persons/search/${surname}`).its("body").should((people) => {
            expect(people).to.have.length(5);
            expect(people.filter(({ text }) => text.includes("Robin"))).to.have.length(1);
            expect(people.filter(({ text }) => text.includes("Morgan"))).to.have.length(2);
            expect(people.some(({ text }) => text.includes("Jamie"))).to.eq(false);
        }).then((people) => {
            const robin = people.find(({ text }) => text.includes("Robin"));
            const avery = people.find(({ text }) => text.includes("Avery"));
            const james = people.find(({ text }) => text.includes("James"));
            // Robin's city is the family's, so it is kept on the family (#13421).
            cy.request(`/api/person/${robin.objid}`).its("body").should("include", {
                City: null,
                CellPhone: "212-555-0101",
                FamId: originalFamilyId,
            });
            cy.request(`/api/family/${originalFamilyId}`).its("body.City").should("eq", "Townsville");
            cy.request(`/api/person/${avery.objid}`).its("body.FamId").should("eq", originalFamilyId);
            cy.request(`/api/person/${james.objid}`).its("body").should("include", {
                ExternalId: externalId,
                City: "Springfield",
            });
        });
    });

    it("warns, then puts back an updated person's details when the import batch is removed", () => {
        importWithoutReview([`James,${surname},${externalId},,212-555-0111,,Townsville`]);
        peopleNamed(["James"]).then(([id]) => {
            cy.request(`/api/person/${id}`).its("body").should("include", { CellPhone: "212-555-0111" }).then(({ City }) => {
                upload([`James,${surname},${externalId},,212-555-0122,,Springfield`]);
                cy.get("#execute-import").click();
                cy.wait("@preview").its("response.statusCode").should("eq", 200);
                cy.get("#accept-duplicate-recommendations").click();
                cy.get("#execute-group-import").click();
                cy.wait("@execute").its("response.statusCode").should("eq", 200);
                cy.get("#summary-updated").should("have.text", "1");
                const imported = { CellPhone: "212-555-0122", City: "Springfield" };
                cy.request(`/api/person/${id}`).its("body").should("include", imported);

                // The batch created nobody, so the confirmation is the only warning.
                cy.get("#summary-check-import").click();
                cy.get("#importBatchRestorable").should("contain.text", "put back: 1");
                cy.contains("button", "Remove Import Batch").click();
                cy.get(".bootbox-confirm").should("contain.text", "put back: 1").find(".bootbox-cancel").click();
                cy.get(".bootbox-confirm").should("not.exist");
                cy.request(`/api/person/${id}`).its("body").should("include", imported);

                cy.contains("button", "Remove Import Batch").click();
                cy.get(".bootbox-confirm .bootbox-accept").click();
                cy.contains('[role="alert"]', "Import batch removed.").should("be.visible");
                cy.request(`/api/person/${id}`).its("body").should("include", { CellPhone: "212-555-0111", City });
            });
        });
    });

    it("adds new members to the existing household on External Person ID reimport", () => {
        const parentId = `${surname}-parent`;
        const childId = `${surname}-child`;
        let familyId;
        importWithoutReview([
            `Taylor,${surname},${parentId},,,family,Townsville`,
            `Jordan,${surname},${childId},,,family,Townsville`,
        ]);
        peopleNamed(["Taylor"]).then(([id]) => {
            cy.request(`/api/person/${id}`).its("body.FamId").then((id) => {
                expect(id).to.be.greaterThan(0);
                familyId = id;
            });
        });

        upload([
            `Cameron,${surname},,,,family,Townsville`,
            `Taylor,${surname},${parentId},,,family,Townsville`,
            `Jordan,${surname},${childId},,,family,Townsville`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.body.duplicates").should("have.length", 2);
        cy.get("#accept-duplicate-recommendations").click();
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "1");
        cy.get("#summary-updated").should("have.text", "2");
        cy.get("#summary-families").should("have.text", "0");
        peopleNamed(["Taylor", "Jordan", "Cameron"]).then((ids) => {
            expect(ids).to.have.length(3);
            ids.forEach((id) => cy.request(`/api/person/${id}`).its("body.FamId").should("eq", familyId));
        });
    });

    it("creates a separate household when reused people belong to different families", () => {
        upload([
            `Blake,${surname},,blake@example.com,,active,Townsville`,
            `Casey,${surname},,casey@example.com,,inactive,Townsville`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-families").should("have.text", "2");
        cy.request(`/api/persons/search/${surname}`).its("body").then((people) => {
            const casey = people.find(({ text }) => text.includes("Casey"));
            cy.request(`/api/person/${casey.objid}`).its("body.FamId").then((familyId) => {
                cy.sessionCsrfToken().then((token) => {
                    cy.request({
                        method: "POST",
                        url: `/api/family/${familyId}/activate/false`,
                        headers: { "X-CSRF-Token": token },
                    }).its("body.success").should("eq", true);
                });
            });
        });
        cy.get("#restart-import-summary").click();

        upload([
            `Blake,${surname},,blake@example.com,,same,Springfield`,
            `Casey,${surname},,casey@example.com,,same,Springfield`,
            `Drew,${surname},,,,same,Springfield`,
        ]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.body.duplicates").should("have.length", 2);
        cy.get("#accept-duplicate-recommendations").click();
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-duplicates-existing").should("have.text", "2");
        cy.get("#summary-imported").should("have.text", "1");
        cy.get("#summary-families").should("have.text", "1");
    });

    it("gives a repeated new ID to one person when both reviewed rows are kept separate", () => {
        const sharedId = `${surname}-kept`;
        importWithoutReview([`Quinn,${surname},,quinn@example.com,,q,Townsville`, `Riley,${surname},,riley@example.com,,r,Townsville`]);

        upload([`Quinn,${surname},${sharedId},quinn@example.com,,shared,Springfield`, `Riley,${surname},${sharedId},riley@example.com,,shared,Springfield`]);
        cy.get("#execute-import").click();
        cy.wait("@preview").its("response.body.duplicates").should("have.length", 2);
        cy.get('#duplicate-review-rows select[data-line="2"]').select("Keep Both");
        cy.get('#duplicate-review-rows select[data-line="3"]').select("Keep Both");
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "2");

        peopleNamed(["Quinn", "Riley"]).then((ids) => {
            expect(ids).to.have.length(4);
            const externalIds = [];
            ids.forEach((id) => cy.request(`/api/person/${id}`).then(({ body }) => externalIds.push(body.ExternalId)));
            cy.then(() => expect(externalIds.filter((value) => value === sharedId)).to.have.length(1));
        });
    });

    it("sends later rows with the same ID to the existing record chosen for the first", () => {
        const sharedId = `${surname}-used`;
        const groups = [`${surname} Choir`, `${surname} Ushers`];
        groups.forEach((groupName) => {
            cy.request("POST", "/api/groups/", { groupName }).its("body.Id").then((id) => groupIds.push(id));
        });
        importWithoutReview([`Sky,${surname},,sky@example.com,,s,Townsville`]);
        peopleNamed(["Sky"]).should("have.length", 1).as("sky");

        upload(
            [`Sky,${surname},${sharedId},sky@example.com,,s,Springfield,${groups[0]}`, `Skyler,${surname},${sharedId},,,s,Springfield,${groups[1]}`],
            `${header},Group`,
        );
        cy.get("#preview-import").click();
        cy.wait("@preview").its("response.body.duplicates").should("have.length", 1);
        cy.get("#accept-duplicate-recommendations").click();
        cy.get('#duplicate-review-rows select[data-line="2"]').find(":selected").should("contain.text", "Use existing record");
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "0");

        peopleNamed(["Sky", "Skyler"]).then((ids) => {
            cy.get("@sky").should("deep.equal", ids);
            groupIds.forEach((groupId) => {
                cy.request(`/api/groups/${groupId}/members`)
                    .its("body.Person2group2roleP2g2rs")
                    .should((members) => expect(members.map(({ PersonId }) => Number(PersonId))).to.deep.equal(ids));
            });
        });
    });
});
