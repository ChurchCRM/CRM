import { checkImportLayout } from "../../support/import-layout";
import { createPersonInEditor } from "../../support/person-editor";

const selectCsvFile = (csv, fileName) => {
    cy.get("#csvFile").selectFile(
        { contents: Cypress.Buffer.from(csv), fileName, mimeType: "text/csv" },
        { force: true },
    );
};

describe("Import people and their groups", () => {
    const lastName = `RosterPeople${Date.now()}`;
    const repeatSurname = `RepeatChoice${Date.now()}`;
    const existingGroup = `${lastName} Class`;
    const newGroup = `${lastName} Study`;
    const repeatGroup = `RepeatGroup${Date.now()}`;
    let existingGroupId;

    const upload = (csv) => {
        selectCsvFile(csv, "people-groups.csv");
        cy.contains("#csv-import-form button", "Upload CSV").click();
        cy.wait("@upload");
        cy.get("#mapping-card").should("be.visible");
    };

    const preview = () => {
        cy.get("#import-group-type").select("Bible Study");
        cy.get("#preview-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);
    };

    const execute = () => {
        cy.get("#execute-group-import").click();
        cy.wait("@execute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-card").should("be.visible");
    };

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/groups/", { groupName: existingGroup, groupType: 4 }, 200)
            .its("body.Id").then((id) => {
                existingGroupId = id;
            });
    });

    after(() => {
        cy.makePrivateAdminAPICall("GET", "/api/groups/", null, 200).then(({ body }) => {
            body.filter(({ Name }) => [existingGroup, newGroup, repeatGroup].includes(Name)).forEach(({ Id }) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${Id}`, null, 200);
            });
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${repeatSurname}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
    });

    it("previews new groups, applies roles per group, and skips memberships when re-run", () => {
        const csv = [
            "FirstName,LastName,ExternalPersonID,Group,Group Role",
            `Amelia,${lastName},${lastName}-001,${existingGroup.toLowerCase()}; ${newGroup},teacher`,
            `Noah,${lastName},,${existingGroup},Unknown role`,
            `Mia,${lastName},,${"x".repeat(51)},`,
            `Jordan,${lastName},,${existingGroup},`,
            `Jordan,${lastName},,${newGroup},`,
        ].join("\n");

        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        checkImportLayout("#upload-card", "#csv-import-form button[type=submit]");
        upload(csv);
        cy.get('.mapping-select[data-header="Group"]').should("have.value", "Group");
        cy.get('.mapping-select[data-header="Group Role"]').should("have.value", "GroupRole");
        checkImportLayout("#mapping-card", "#group-mapping", "#preview-import");
        preview();
        cy.get("#preview-group-names li").should("have.length", 1).and("have.text", newGroup);
        cy.get("#preview-unresolved-groups").should("contain.text", "4");
        cy.get("#preview-unknown-roles").should("be.visible").find("tbody tr").should(($rows) => {
            expect([...$rows].map((row) => [...row.cells].map((cell) => cell.textContent))).to.deep.eq([
                ["2", `Amelia ${lastName}`, newGroup, "teacher"],
                ["3", `Noah ${lastName}`, existingGroup, "Unknown role"],
            ]);
        });
        cy.get("#preview-people-review-rows tr").should("have.length", 1).first().within(() => {
            cy.get("td").eq(0).should("have.text", "6");
            cy.get("td").eq(1).should("have.text", `Jordan ${lastName}`);
            cy.get("select[data-repeated-line='6']").should("have.value", "separate");
        });
        cy.get("#preview-repeated-name-help").should("not.be.visible");
        cy.get(
            "#preview-existing-name-help, #preview-shared-external-id-help, #preview-new-namesake-help",
        ).should("not.be.visible");
        checkImportLayout("#group-preview-card", "#preview-ambiguous-people-help", "#execute-group-import");
        cy.request("/api/groups/").its("body").should((groups) => {
            expect(groups.some(({ Name }) => Name === newGroup)).to.eq(false);
        });
        execute();
        checkImportLayout("#summary-card", "#group-summary", "#restart-import-summary");
        cy.get("#summary-imported").should("have.text", "5");
        cy.get("#summary-skipped").should("have.text", "0");
        cy.get("#summary-memberships-added").should("have.text", "5");
        cy.get("#summary-groups-created").should("have.text", "1");
        cy.get("#summary-unresolved-groups").should("have.text", "1");

        cy.get("#restart-import-summary").click();
        upload(csv);
        preview();
        cy.get("#preview-existing-groups").should("be.visible");
        cy.get("#duplicate-review-rows tr").should("have.length", 1).and("contain.text", `${lastName}-001`);
        cy.get("#accept-duplicate-recommendations").click();
        execute();
        cy.get("#summary-imported").should("have.text", "0");
        cy.get("#summary-memberships-added").should("have.text", "0");
        cy.get("#summary-memberships-skipped").should("have.text", "3");
        cy.get("#summary-groups-created").should("have.text", "0");

        cy.get("#restart-import-summary").click();
        upload(`FirstName,LastName,ExternalPersonID,Group,Group Role\nNoah,${lastName},,,\nNoah,${lastName},,${newGroup},`);
        preview();
        cy.get("#preview-unknown-roles").should("not.be.visible");
        cy.get("#preview-people-review-rows tr").should("have.length", 2)
            .first().should("contain.text", "A new person will be added.");
        // Noah is repeated in the file and already saved, so one row carries both
        // conditions and both pieces of recovery advice.
        cy.get("#preview-people-review-rows tr").eq(1)
            .should("contain.text", "Name repeated in the file. Row will be skipped.")
            .and("contain.text", "Name already in ChurchCRM. Row will be skipped.");
        cy.get(
            "#preview-repeated-name-help, #preview-existing-name-help, #preview-new-namesake-help",
        ).should("be.visible");
        cy.get("#preview-shared-external-id-help").should("not.be.visible");
        checkImportLayout("#group-preview-card", "#preview-new-namesake-help", "#execute-group-import");

        cy.request(`/api/groups/${existingGroupId}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
            expect(members.map(({ Person, RoleId }) => [Person.FirstName, RoleId])).to.have.deep.members([
                ["Amelia", 1],
                ["Noah", 2],
                ["Jordan", 2],
            ]);
        });
        cy.request("/api/groups/").its("body").then((groups) => {
            const group = groups.find(({ Name }) => Name === newGroup);
            expect(group.Type).to.eq(3);
            cy.request(`/api/groups/${group.Id}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                expect(members.map(({ Person, RoleId }) => [Person.FirstName, RoleId])).to.have.deep.members([
                    ["Amelia", 1],
                    ["Jordan", 1],
                ]);
            });
        });
    });

    it("lets the admin choose Separate people or Same person for a repeated name without ExternalPersonID", () => {
        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        upload(`FirstName,LastName,ExternalPersonID,Group\nPat,${repeatSurname},,${repeatGroup}\nPAT,${repeatSurname},,${repeatGroup}`);
        preview();
        cy.get("#preview-people-review-rows select[data-repeated-line='3']")
            .should("have.value", "separate")
            .find("option").then(($options) => {
                expect($options.toArray().map((opt) => opt.textContent)).to.deep.eq([
                    "Separate people",
                    "Same person (CSV row 2)",
                ]);
            });
        cy.get("#preview-people-review-rows").should("not.contain.text", "Name repeated in the file. Row will be skipped.");
        cy.get("#preview-ambiguous-people-help").should("not.be.visible");
        cy.get("#preview-people-review-rows select[data-repeated-line='3']").select("same");
        execute();
        cy.get("#summary-imported").should("have.text", "1");
        cy.get("#summary-memberships-added").should("have.text", "1");
    });

    it("shows retry guidance for an unresolved group and an already-imported blank-Group row", () => {
        const badGroup = "x".repeat(51);
        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        upload([
            "FirstName,LastName,ExternalPersonID,Group",
            `Retry,${lastName},,`,
            `Fix,${lastName},,${badGroup}`,
        ].join("\n"));
        preview();
        cy.get("#preview-unresolved-groups").should("be.visible");
        cy.get("#preview-ambiguous-people-help").should("be.visible");
        cy.get("#preview-people-review-table").should("not.be.visible");
        execute();
        cy.get("#summary-imported").should("have.text", "2");

        cy.get("#restart-import-summary").click();
        upload([
            "FirstName,LastName,ExternalPersonID,Group",
            `Retry,${lastName},,`,
            `Fix,${lastName},,${badGroup}`,
        ].join("\n"));
        preview();
        cy.get("#preview-unresolved-groups").should("be.visible");
        cy.get("#preview-people-review-rows tr").should("have.length", 2);
        cy.get("#preview-ambiguous-people-help").should("be.visible");
        cy.get("#preview-new-namesake-help").should("be.visible");

        cy.get("#edit-import-mapping").click();
        cy.get("#restart-import").click();
        upload([
            "FirstName,LastName,ExternalPersonID,Group",
            `Retry,${lastName},,`,
            `Fix,${lastName},,${existingGroup}`,
        ].join("\n"));
        preview();
        cy.get("#preview-unresolved-groups").should("not.be.visible");
        cy.get("#preview-people-review-rows tr").should("have.length", 2);
        cy.get("#preview-ambiguous-people-help").should("be.visible");
        cy.get("#preview-new-namesake-help").should("be.visible");

        cy.get("#edit-import-mapping").click();
        cy.get("#restart-import").click();
        upload(["FirstName,LastName,ExternalPersonID,Group", `Retry,${lastName},,`].join("\n"));
        preview();
        cy.get("#preview-unresolved-groups").should("not.be.visible");
        cy.get("#preview-people-review-rows tr").should("have.length", 1)
            .and("contain.text", "A new person will be added.");
        cy.get("#preview-ambiguous-people-help").should("be.visible");
    });

    it("shows matched names with an apostrophe as typed", () => {
        const name = `Sean O'${lastName}`;
        const csv = [
            "FirstName,LastName,ExternalPersonID,Group",
            `Sean,O'${lastName},${lastName}-sean,${existingGroup}`,
            `Sean,O'${lastName},${lastName}-sean,${newGroup}`,
        ].join("\n");

        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("execute");
        cy.visit("/admin/import/people");
        upload(csv);
        preview();
        cy.get("#preview-people-review-rows tr").should("have.length", 1)
            .find("td").eq(2).should("have.text", `${name} (CSV row 2)`);
        execute();

        cy.get("#restart-import-summary").click();
        upload(csv);
        preview();
        cy.get("#duplicate-review-rows li").first().should("contain.text", `${name} (person ID `)
            .and("not.contain.text", "&#39;");

        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            const matches = body.filter(({ text }) => text === name);
            expect(matches).to.have.length(1);
            cy.visit("/admin/import/people");
            upload(["FirstName,LastName,Group", `Sean,O'${lastName},${existingGroup}`].join("\n"));
            preview();
            cy.get("#preview-people-review-rows tr").should("have.length", 1)
                .find("td").eq(2).should("have.text", `${name} (person ID ${matches[0].objid})`);
        });
    });
});

describe("Shared saved External Person ID in the group import preview", () => {
    const lastName = `SharedId${Date.now()}`;
    const group = `${lastName} Study`;
    const sharedId = `${lastName}-shared`;

    after(() => {
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            cy.cleanupImportedPeople(body.map(({ objid }) => objid));
        });
    });

    it("shows the shared-ID advice without claiming the CSV name exists", () => {
        createPersonInEditor({ FirstName: "SharedOne", LastName: lastName, ExternalID: sharedId });
        createPersonInEditor({ FirstName: "SharedTwo", LastName: lastName, ExternalID: sharedId });

        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/csv/preview-groups").as("preview");
        cy.visit("/admin/import/people");
        selectCsvFile(
            [
                "FirstName,LastName,ExternalPersonID,Group",
                `Different,${lastName},${sharedId},${group}`,
            ].join("\n"),
            "shared-id.csv",
        );
        cy.contains("#csv-import-form button", "Upload CSV").click();
        cy.wait("@upload");
        cy.get("#mapping-card").should("be.visible");
        cy.get("#import-group-type").select("Bible Study");
        cy.get("#preview-import").click();
        cy.wait("@preview").its("response.statusCode").should("eq", 200);

        cy.get("#preview-people-review-rows tr").should("have.length", 1)
            .should(
                "contain.text",
                "External Person ID matches multiple people in ChurchCRM. Row will be skipped.",
            )
            .and("not.contain.text", "Name already in ChurchCRM")
            .and("not.contain.text", "Name repeated in the file");
        cy.get("#preview-shared-external-id-help").should("be.visible")
            .and("contain.text", "correct the External Person IDs stored in ChurchCRM")
            .and("contain.text", "add the group membership in ChurchCRM");
        cy.get(
            "#preview-repeated-name-help, #preview-existing-name-help, #preview-new-namesake-help",
        ).should("not.be.visible");
    });
});

describe("Translated CSV import group types", () => {
    const customName = `CustomImportType${Date.now()}`;
    let customOptionId;
    let originalLocale;

    const setAdminLanguage = (value) =>
        cy.makePrivateAdminAPICall(
            "POST", "/api/user/1/setting/ui.locale", { value }, 200
        );

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/api/user/1/setting/ui.locale", null, 200)
            .then(({ body }) => {
                originalLocale = body.value;
            });

        setAdminLanguage("fr_FR");
        cy.adminRequestLogin();

        cy.sessionCsrfToken().then((csrf) => {
            cy.request({
                method: "POST",
                url: "/admin/api/options/3",
                headers: { "X-CSRF-Token": csrf },
                body: { name: customName },
            }).then(({ body }) => {
                customOptionId = body.optionId;
                expect(body.optionName).to.eq(customName);
            });
        });
    });

    after(() => {
        if (originalLocale !== undefined) {
            setAdminLanguage(originalLocale);
        }

        if (customOptionId !== undefined) {
            cy.adminRequestLogin();
            cy.sessionCsrfToken().then((csrf) => {
                cy.request({
                    method: "DELETE",
                    url: `/admin/api/options/3/${customOptionId}`,
                    headers: { "X-CSRF-Token": csrf },
                });
            });
        }
    });

    it("translates seeded group types and preserves custom labels and option IDs", () => {

        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("upload");
        cy.visit("/admin/import/people");

        cy.window().should((win) => {
            expect(
                win.jQuery._data(
                    win.document.querySelector("#csv-import-form"), "events"
                )
            ).to.have.property("submit");
        });

        selectCsvFile(
            "FirstName,LastName,Group\nCamille,TranslationTest,NewStudyGroup",
            "translated-groups.csv",
        );

        cy.get('#csv-import-form button[type="submit"]').click();
        cy.wait("@upload").its("response.statusCode").should("eq", 200);

        cy.get('.mapping-select[data-header="Group"]')
            .should("have.value", "Group");

        cy.get("#import-group-type")
            .select("Étude biblique")
            .should("have.value", "3");

        cy.get("#import-group-type option:selected")
            .should("have.text", "Étude biblique");

        cy.get("#import-group-type")
            .select(customName)
            .then(($select) => {
                expect($select.val()).to.eq(String(customOptionId));
            });

        cy.get("#import-group-type option:selected")
            .should("have.text", customName);
    });
});
