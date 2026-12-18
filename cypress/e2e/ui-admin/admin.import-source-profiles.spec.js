describe("Import source profiles", () => {
    const fixtureDir = "cypress/fixtures/import-profiles";
    const familyIds = [];
    const profiles = [
        {
            id: "planning-center",
            name: "Planning Center",
            people: {
                "Person ID": "ExternalPersonID",
                "First Name": "FirstName",
                "Given Name": "",
                "Household ID": "ExternalFamilyID",
                "Home Email": "Email",
                "Home Address Street Line 1": "Address1",
            },
            giving: { family: "Household ID", date: "Donation Date", amount: "Donation Amount", fund: "Fund Name" },
        },
        {
            id: "breeze",
            name: "Breeze",
            people: { "Breeze ID": "ExternalPersonID", "Family ID": "ExternalFamilyID", "ZIP Code": "Zip" },
            giving: { family: "Name", date: "Date", amount: "Contribution Amount", fund: "Fund" },
        },
        {
            id: "churchtrac",
            name: "ChurchTrac",
            people: { "Family Name": "", "Family Address": "Address1", "Mobile Phone": "MobilePhone" },
            giving: { family: "Giver", date: "Date", amount: "Amount", fund: "Category", method: "" },
        },
        {
            id: "church-community-builder",
            name: "Church Community Builder (Pushpay ChMS)",
            people: { "Individual ID": "ExternalPersonID", "Family ID": "ExternalFamilyID", "Primary Email": "Email" },
            giving: { family: "Family ID", date: "Transaction Date", amount: "Transaction Amount", fund: "Fund" },
        },
        {
            id: "spreadsheet",
            name: "Spreadsheet or Other System",
            people: { "Preferred First Name": "FirstName", "FamilyID": "FamilyID", "Personal Email": "Email" },
            giving: { family: "Family Name", date: "Gift Date", amount: "Gift Amount", fund: "Fund" },
        },
    ];

    function uploadPeople(source, fixture = `${source}-people.csv`) {
        cy.visit("/admin/import/people");
        cy.get("#import-source").select(source);
        cy.get("#csvFile").selectFile(`${fixtureDir}/${fixture}`, { force: true });
        cy.get("#csv-import-form").submit();
        cy.wait("@uploadPeople").its("response.statusCode").should("eq", 200);
        cy.get("#mapping-card").should("be.visible");
    }

    function submitFinance(action = "next") {
        cy.get(`#finance-import-form button[value="${action}"]`).click();
        cy.wait("@financeImport").its("response.statusCode").should("eq", 303);
    }

    function uploadGiving(profile) {
        cy.visit("/admin/import/finance");
        submitFinance();
        cy.get("#import-source").select(profile.id);
        cy.get("#finance-import-file").selectFile(`${fixtureDir}/${profile.id}-giving.csv`, { force: true });
        submitFinance();
    }

    beforeEach(() => {
        cy.freshAdminFormLogin();
        cy.intercept("POST", "**/admin/api/import/csv/upload").as("uploadPeople");
        cy.intercept("POST", "**/admin/api/import/csv/execute").as("importPeople");
        cy.intercept("POST", "**/admin/import/finance").as("financeImport");
    });

    after(() => cy.cleanupFamilies(familyIds));

    it("helps an admin get the right files before uploading", () => {
        const visibleGuide = () => cy.get("#import-source-guide [data-source]:visible").should("have.length", 1);

        cy.visit("/admin/import/people");
        visibleGuide().should("contain.text", "Keep the column names in the first row");

        cy.get("#import-source").select("planning-center");
        visibleGuide()
            .should("contain.text", "Generate and send CSV")
            .and("contain.text", "By Donation")
            .and("contain.text", "member list")
            .and("contain.text", "Add people to groups from a CSV with one membership per row.")
            .and("contain.text", "before you cancel")
            .and("contain.text", "set up recurring gifts again")
            .and("contain.text", "History such as tags and attendance cannot be imported from this screen.");

        cy.get("#import-source").select("breeze");
        visibleGuide()
            .should("contain.text", "Manage Account")
            .and("contain.text", "export one year at a time")
            .and("contain.text", "Add people to groups from a CSV with one membership per row.")
            .and("contain.text", "Save As");

        cy.get("#import-source").select("churchtrac");
        visibleGuide()
            .should("contain.text", "Export to CSV")
            .and("contain.text", "Category Detail by Date")
            .and("contain.text", "Import Group Rosters");
        visibleGuide().contains("a", "Import Group Rosters").should("have.attr", "href").and("match", /\/admin\/import\/rosters$/);

        cy.get("#import-source").select("church-community-builder");
        visibleGuide()
            .should("contain.text", "Export Individuals")
            .and("contain.text", "Transaction Detail")
            .and("contain.text", "Add people to groups from a CSV with one membership per row.");

        cy.get("#import-source").select("spreadsheet");
        visibleGuide()
            .should("contain.text", "For a different church system, ask us for help")
            .and("contain.text", "History such as tags and attendance cannot be imported from this screen.");

        cy.visit("/admin/import/finance");
        submitFinance();
        cy.get("#import-source").select("breeze");
        visibleGuide().should("contain.text", "choose Contributions");
    });

    for (const profile of profiles) {
        it(`suggests people, household and giving columns for ${profile.name}`, () => {
            uploadPeople(profile.id);
            cy.get("#people-import-source-name").should("have.text", profile.name);
            for (const [header, field] of Object.entries(profile.people)) {
                cy.get(`#mapping-tbody select[data-header="${header}"]`).should("have.value", field);
            }

            if (profile.id === "planning-center") {
                cy.get("#execute-import").click();
                cy.wait("@importPeople").its("response.statusCode").should("eq", 200);
                cy.get("#summary-imported").should("have.text", "2");
                cy.get("#summary-families").should("have.text", "1");
                cy.request("/api/families/search/ProfileSample").then(({ body }) => {
                    expect(body.Families).to.have.length(1);
                    familyIds.push(body.Families[0].Id);
                });
                cy.request("/api/persons/search/ProfileSample").then(({ body }) => {
                    expect(body.map((person) => person.text)).to.have.members(["Anna ProfileSample", "Sam ProfileSample"]);
                });
            }

            uploadGiving(profile);
            cy.get("#finance-import-source-name").should("have.text", profile.name);
            for (const [field, header] of Object.entries(profile.giving)) {
                const select = cy.get(`#finance-map-${field}`);
                if (header === "") {
                    select.should("have.value", "");
                } else {
                    select.find("option:selected").should("contain.text", `${header} (`);
                }
            }

            submitFinance();
            cy.get("#finance-family-counts").should("have.text", profile.id === "planning-center" ? "1 matched, 0 to review" : "0 matched, 1 to review");
            submitFinance("cancel");
        });
    }

    it("adds standard People matches while respecting ChurchTrac column meanings", () => {
        const fixture = "churchtrac-people.csv";
        const standardFields = {
            "Membership Date": "MembershipDate",
            Classification: "Classification",
            "Family Role": "FamilyRole",
            "Envelope Number": "Envelope",
            "Disabled (Person Property)": "pprop_1",
        };
        const column = (header) => cy.get(`#mapping-tbody select[data-header="${header}"]`);

        for (const [source, familyId, familyName] of [
            ["spreadsheet", "FamilyID", "LastName"],
            ["churchtrac", "ExternalFamilyID", ""],
        ]) {
            uploadPeople(source, fixture);
            for (const [header, field] of Object.entries(standardFields)) {
                column(header).should("have.value", field);
            }
            column("Highest Degree Received (Person Custom)").invoke("val").should("match", /^pcustom_c\d+$/);
            column("Family ID").should("have.value", familyId);
            column("Family Name").should("have.value", familyName);
            column("Last Name").should("have.value", "LastName");
        }
    });

    it("starts with fresh suggestions on another upload after a manual change", () => {
        const profile = profiles[0];
        uploadPeople(profile.id);
        cy.get('#mapping-tbody select[data-header="Home Email"]').select("WorkEmail");
        cy.get("#restart-import").click();
        cy.get("#csvFile").selectFile(`${fixtureDir}/planning-center-people.csv`, { force: true });
        cy.get("#csv-import-form").submit();
        cy.wait("@uploadPeople");
        cy.get('#mapping-tbody select[data-header="Home Email"]').should("have.value", "Email");

        uploadGiving(profile);
        cy.get("#finance-map-family").select("0");
        submitFinance();
        submitFinance("back");
        cy.get("#finance-map-family").should("have.value", "0");
        submitFinance("back");
        cy.get("#finance-import-file").selectFile(`${fixtureDir}/planning-center-giving.csv`, { force: true });
        submitFinance();
        cy.get("#finance-map-family option:selected").should("contain.text", "Household ID (");
        submitFinance("cancel");
    });
});
