import { checkImportLayout } from "../../support/import-layout";

describe("Import a season of group rosters", () => {
    const suffix = `SeasonRoster${Date.now()}`;
    const study = `${suffix} Study`;
    const helpers = `${suffix} Helpers`;
    const unmatchedGroup = `${suffix} Skipped`;
    let deceasedId;
    const upload = (csv, alias) => {
        cy.window().should((win) => {
            expect(win.jQuery._data(win.document.querySelector("#csv-import-form"), "events")).to.have.property("submit");
        });
        cy.get("#csvFile").selectFile(
            { contents: Cypress.Buffer.from(csv), fileName: "roster.csv", mimeType: "text/csv" },
            { force: true },
        );
        cy.get('#csv-import-form button[type="submit"]').click();
        cy.wait(alias).its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
    };

    after(() => {
        cy.makePrivateAdminAPICall("GET", "/api/groups/", null, 200).then(({ body }) => {
            body.filter(({ Name }) => [study, helpers, unmatchedGroup].includes(Name)).forEach(({ Id }) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${Id}`, null, 200);
            });
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${suffix}`, null, 200).then(({ body }) => {
            const ids = body.map(({ objid }) => objid);
            if (deceasedId) ids.push(deceasedId);
            cy.cleanupImportedPeople(ids);
        });
    });

    it("matches ID before name, lets staff resolve or skip rows, and skips duplicate memberships", () => {
        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("peopleUpload");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("peopleImport");
        cy.intercept("POST", "**/admin/api/import/roster/upload").as("upload");
        cy.intercept("POST", "**/admin/api/import/roster/preview").as("preview");
        cy.intercept("POST", "**/admin/api/import/roster/execute").as("execute");
        cy.intercept("POST", "**/people/person/*/edit").as("markDeceased");
        cy.intercept("GET", "**/api/persons/search/**").as("personSearch");

        cy.visit("/admin/import/people");
        upload([
            "FirstName,LastName,ExternalPersonID",
            `Jordan,${suffix},000142`,
            `Taylor,${suffix},Jordan ${suffix}`,
            `Casey,${suffix},`,
            `Morgan,${suffix},${suffix}-004`,
        ].join("\n"), "@peopleUpload");
        cy.get("#execute-import").click();
        cy.wait("@peopleImport").its("response.statusCode").should("eq", 200);
        cy.get("#summary-imported").should("have.text", "4");

        cy.request(`/api/persons/search/${suffix}`).its("body").then((people) => {
            deceasedId = people.find(({ text }) => text.includes("Morgan")).objid;
            cy.visit(`/people/person/${deceasedId}/edit`);
            cy.get("#IsDeceased").check();
            cy.get("#DateDeceased").clear().type("2020-01-01");
            cy.get('button[name="PersonSubmit"]').click();
            cy.wait("@markDeceased");
            cy.get("#person-profile-header").should("be.visible");
        });

        cy.visit("/admin/import");
        const rosterLink = '#importRosters a[href$="/admin/import/rosters"]';
        checkImportLayout(rosterLink);
        cy.get(rosterLink).click();
        checkImportLayout("#upload-card", "#csv-import-form button[type=submit]");
        const csv = [
            "Small Group,Legacy Match,Position",
            `${study},Jordan ${suffix},Teacher`,
            `${study.toLowerCase()},Jordan ${suffix},Student`,
            `${study},Casey ${suffix},`,
            `${helpers},Renamed person,Teacher`,
            `${unmatchedGroup},ID not found,`,
            `${unmatchedGroup},${suffix}-004,Teacher`,
        ].join("\n");

        const preview = (checkLayout = false) => {
            upload(csv, "@upload");
            cy.get('.mapping-select[data-header="Small Group"]').select("Group");
            cy.get('.mapping-select[data-header="Legacy Match"] option[value="Person"]').should("have.text", "Name or ID in File");
            cy.get('.mapping-select[data-header="Legacy Match"]').select("Person");
            cy.get('.mapping-select[data-header="Position"]').select("GroupRole");
            cy.get("#import-group-type").select("Sunday School Class");
            if (checkLayout) checkImportLayout("#mapping-card", "#preview-import");
            cy.get("#preview-import").click();
            cy.wait("@preview").its("response.statusCode").should("eq", 200);
            cy.get("#roster-match-card").should("be.visible");
            cy.get("#roster-match-rows tr").should("have.length", 3);
            if (checkLayout) checkImportLayout("#roster-match-card", "#preview-resolved-roster");
            cy.contains("#roster-match-rows tr", "ID not found").should("contain.text", unmatchedGroup);
            cy.get('#roster-match-rows select[data-line="5"]').siblings(".ts-wrapper").find("input").type(suffix);
            cy.wait("@personSearch");
            cy.contains(".ts-dropdown .option", `Jordan ${suffix}`).click();
            cy.get("#preview-resolved-roster").click();
            cy.wait("@preview").its("response.statusCode").should("eq", 200);
            cy.get("#preview-unmatched-people").should("contain.text", "6");
            cy.get("#preview-unmatched-people").should("contain.text", "7");
            cy.get("#preview-roster-groups tr").should("have.length", 2);

            // Change row 5's person on the roster preview (Jordan -> Casey),
            // then return to People Matching: it must show Casey, not the
            // stale Jordan selection, and staff can clear and re-select
            // there (#14754).
            cy.get('#preview-roster-rows select[data-line="5"]').siblings(".ts-wrapper").find("input").type(suffix);
            cy.wait("@personSearch");
            cy.contains(".ts-dropdown .option", `Casey ${suffix}`).click();
            cy.wait("@preview").its("response.statusCode").should("eq", 200);
            cy.get('#preview-roster-rows select[data-line="5"]').siblings(".ts-wrapper")
                .should("contain.text", `Casey ${suffix}`);
            cy.get("#edit-roster-matches").click();
            cy.get("#roster-match-card").should("be.visible");
            cy.get('#roster-match-rows select[data-line="5"]').siblings(".ts-wrapper")
                .should("contain.text", `Casey ${suffix}`)
                .and("not.contain.text", `Jordan ${suffix}`);
            cy.get('#roster-match-rows select[data-line="5"]').siblings(".ts-wrapper").find(".clear-button").click();
            cy.get('#roster-match-rows select[data-line="5"]').should("have.value", "");
            cy.get('#roster-match-rows select[data-line="5"]').siblings(".ts-wrapper").find("input").type(suffix);
            cy.wait("@personSearch");
            cy.contains(".ts-dropdown .option", `Jordan ${suffix}`).click();
            cy.get("#preview-resolved-roster").click();
            cy.wait("@preview").its("response.statusCode").should("eq", 200);
            cy.get("#group-preview-card").should("be.visible");
            cy.get('#preview-roster-rows select[data-line="5"]').siblings(".ts-wrapper")
                .should("contain.text", `Jordan ${suffix}`);
        };

        const execute = () => {
            cy.get("#execute-group-import").click();
            cy.wait("@execute").its("response.statusCode").should("eq", 200);
            cy.get("#summary-card").should("be.visible");
            cy.get("#summary-unmatched-people").should("have.text", "2");
        };

        preview(true);
        cy.contains("#preview-roster-groups tr", study).find("td").then(($cells) => {
            expect($cells.toArray().map((cell) => cell.textContent)).to.deep.eq([study, "Create Group", "2", "1"]);
        });
        checkImportLayout("#group-preview-card", "#execute-group-import");
        execute();
        checkImportLayout("#summary-card", "#group-summary", "#restart-import-summary");
        cy.get("#summary-memberships-added").should("have.text", "3");
        cy.get("#summary-memberships-skipped").should("have.text", "1");
        cy.get("#summary-groups-created").should("have.text", "2");

        cy.get("#restart-import-summary").click();
        preview();
        cy.contains("#preview-roster-groups tr", study).find("td").then(($cells) => {
            expect($cells.toArray().map((cell) => cell.textContent)).to.deep.eq([study, "Existing Group", "0", "3"]);
        });
        execute();
        cy.get("#summary-memberships-added").should("have.text", "0");
        cy.get("#summary-memberships-skipped").should("have.text", "4");
        cy.get("#summary-groups-created").should("have.text", "0");

        cy.request("/api/groups/").its("body").then((groups) => {
            expect(groups.some(({ Name }) => Name === unmatchedGroup)).to.eq(false);
            for (const [name, expected] of [[study, [["Taylor", 1], ["Casey", 2]]], [helpers, [["Jordan", 1]]]]) {
                const { Id } = groups.find(({ Name }) => Name === name);
                cy.request(`/api/groups/${Id}/members`).its("body.Person2group2roleP2g2rs").should((members) => {
                    expect(members.map(({ Person, RoleId }) => [Person.FirstName, RoleId])).to.have.deep.members(expected);
                });
            }
        });
    });

    it("auto-maps and imports a roster using separate First Name and Last Name columns (#13402)", () => {
        const splitGroup = `${suffix} SplitNames`;
        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/roster/upload").as("splitUpload");
        cy.intercept("POST", "**/admin/api/import/roster/preview").as("splitPreview");
        cy.intercept("POST", "**/admin/api/import/roster/execute").as("splitExecute");
        cy.intercept("GET", "**/api/persons/search/**").as("splitPersonSearch");

        cy.visit("/admin/import/rosters");
        cy.get('a[href$="/admin/demo/import-pack/group-roster.csv"]').should("be.visible");
        cy.request("/admin/demo/import-pack/group-roster.csv").its("body").should("include", "First Name,Last Name");

        const splitCsv = [
            "Group,First Name,Last Name,Role",
            `${splitGroup},Jordan,${suffix},Member`,
        ].join("\n");
        cy.get("#dropzone").selectFile(
            { contents: Cypress.Buffer.from(splitCsv), fileName: "split-roster.csv", mimeType: "text/csv" },
            { action: "drag-drop" },
        );
        cy.get('#csv-import-form button[type="submit"]').click();
        cy.wait("@splitUpload").its("response.statusCode").should("eq", 200);
        cy.get('#mapping-tbody .mapping-select[data-header="Group"]').should("have.value", "Group");
        cy.get('#mapping-tbody .mapping-select[data-header="First Name"]').should("have.value", "FirstName");
        cy.get('#mapping-tbody .mapping-select[data-header="Last Name"]').should("have.value", "LastName");
        cy.get('#mapping-tbody .mapping-select[data-header="Role"]').should("have.value", "GroupRole");
        cy.get("#import-group-type").select("Sunday School Class");

        cy.get("#preview-import").click();
        cy.wait("@splitPreview").its("response.statusCode").should("eq", 200);
        cy.get("#roster-match-card").should("not.be.visible");
        cy.get("#group-preview-card").should("be.visible");
        cy.get("#preview-roster-rows-section").should("be.visible");
        cy.get("#preview-roster-rows tr").should("have.length", 1).first()
            .should("contain.text", `Jordan ${suffix}`)
            .and("contain.text", splitGroup)
            .and("contain.text", "Add");
        // Override automatic match (Jordan -> Casey) directly in the preview before importing (#13407).
        cy.get("#preview-roster-rows-section .ts-control").click();
        cy.get("#preview-roster-rows-section .ts-control input").type(suffix);
        cy.wait("@splitPersonSearch");
        cy.get("body > .ts-dropdown:visible .option").contains(`Casey ${suffix}`).click();
        cy.wait("@splitPreview").its("response.statusCode").should("eq", 200);
        cy.get("#preview-roster-rows tr").first().should("contain.text", `Casey ${suffix}`);
        cy.get("#execute-group-import").click();
        cy.wait("@splitExecute").its("response.statusCode").should("eq", 200);
        cy.get("#summary-memberships-added").should("have.text", "1");

        cy.makePrivateAdminAPICall("GET", "/api/groups/", null, 200).then(({ body }) => {
            const created = body.find(({ Name }) => Name === splitGroup);
            expect(created, "split-name group created").to.exist;
            cy.makePrivateAdminAPICall("GET", `/api/groups/${created.Id}/members`, null, 200).then(({ body: membersBody }) => {
                expect(membersBody.Person2group2roleP2g2rs.map(({ Person }) => Person.FirstName)).to.deep.eq(["Casey"]);
                cy.makePrivateAdminAPICall("DELETE", `/api/groups/${created.Id}`, null, 200);
            });
        });
    });

    it("suggests only the first matching column per roster field when headers share an alias (#14444)", () => {
        const csv = [
            "Group,Person,Full Name,Role",
            "Choir,Taylor,Taylor Alias,Member",
        ].join("\n");

        cy.adminRequestLogin();
        cy.intercept("POST", "**/admin/api/import/roster/upload").as("aliasUpload");
        cy.visit("/admin/import/rosters");
        upload(csv, "@aliasUpload");
        cy.get('.mapping-select[data-header="Group"]').should("have.value", "Group");
        cy.get('.mapping-select[data-header="Person"]').should("have.value", "Person");
        cy.get('.mapping-select[data-header="Full Name"]').should("have.value", "");
        cy.get('.mapping-select[data-header="Role"]').should("have.value", "GroupRole");
    });
});
