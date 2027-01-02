/// <reference types="cypress" />

import { createPersonInEditor } from "../../../support/person-editor";
import { deactivateFamilyOnly } from "../../../support/people-status-fixtures";

// Seed facts (cypress/data/seed.sql): July birthdays are Constance Hart (cls 1),
// Ruben Ray (cls 2), Lorraine Diaz (cls 3), Darren Campbell (cls 5) and six
// unclassified people such as Austin Robertson. July wedding anniversaries are
// Sherri Gordon (cls 2) and Franklin + Julie Beck (cls 0). Property 1
// "Disabled" is on Franklin Beck (cls 0) and eleven "Boby Hall" rows (cls 1).
// Other admin specs add unclassified people with July birthdays, so counts on
// unfiltered runs are lower bounds.

const REPORTS = [
    "person-by-property",
    "birthdays",
    "membership-anniversaries",
    "recent-friends",
    "missing-people",
    "attendance",
    "wedding-anniversaries",
    "people-by-grade",
    "birthdays-anniversaries",
];

const MONTH_NAMES = [
    "January", "February", "March", "April", "May", "June",
    "July", "August", "September", "October", "November", "December",
];

// The server computes next month in the seeded sTimeZone (America/Detroit),
// which can differ from both the browser and UTC around month boundaries.
function acceptableNextMonths() {
    const now = new Date();
    const detroit = Number(new Intl.DateTimeFormat("en-US", { timeZone: "America/Detroit", month: "numeric" }).format(now));
    return [now.getMonth() + 1, now.getUTCMonth() + 1, detroit].map((m) => String((m % 12) + 1));
}

function rows() {
    return cy.get("#reportResults tbody tr");
}

describe("People Reports (#9914, #9915)", () => {
    const followUpFamilyIds = [];
    const followUpPeopleIds = [];

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        cy.setupAdminSession();
        cy.cleanupPeople(followUpPeopleIds);
        cy.cleanupFamilies(followUpFamilyIds);
    });

    it("lists the nine people reports", () => {
        cy.visit("/people/reports");
        cy.get("body").should("not.contain", "Fatal error");
        cy.get("#peopleReports a[id^='report-']").should("have.length", REPORTS.length);
        cy.get('#peopleReports a[href$="/people/reports/directory"]').should("exist");
        cy.get('#peopleReports a[href$="/people/reports/letters-and-labels"]').should("exist");
        REPORTS.forEach((slug) => {
            cy.get(`#report-${slug}`).should("have.attr", "href").and("include", `/people/reports/${slug}`);
        });
    });

    it("is reachable from the Data/Reports menu next to Queries", () => {
        cy.visit("/people/dashboard");
        cy.get('a[href$="/people/reports"]').should("exist");
        cy.get('a[href$="QueryList.php"]').should("not.exist");
    });

    it("month dropdown lists the twelve months and defaults to next month", () => {
        cy.visit("/people/reports/birthdays");
        cy.get("#month option").then(($opts) => {
            expect([...$opts].map((o) => o.textContent.trim())).to.deep.equal(MONTH_NAMES);
            expect([...$opts].map((o) => o.value)).to.deep.equal(MONTH_NAMES.map((_, i) => String(i + 1)));
        });
        cy.get("#month").invoke("val").should("be.oneOf", acceptableNextMonths());
    });

    it("classification options come from list_lst with Unassigned last", () => {
        cy.visit("/people/reports/birthdays");
        cy.get("#classification").should("have.attr", "multiple");
        cy.get("#classification option").then(($opts) => {
            const options = [...$opts].map((o) => [o.value, o.textContent.trim()]);
            expect(options).to.deep.equal([
                ["1", "Member"],
                ["2", "Regular Attender"],
                ["3", "Guest"],
                ["5", "Non-Attender"],
                ["4", "Non-Attender (staff)"],
                ["0", "Unassigned"],
            ]);
        });
    });

    it("Birthdays for July returns the seeded birthdays with every classification", () => {
        cy.visit("/people/reports/birthdays?month=7");
        rows().should("have.length.at.least", 10);
        cy.get("#reportResults tbody").should("contain", "Constance Hart");
        cy.get("#reportResults tbody").should("contain", "Ruben Ray");
        cy.get("#reportResults tbody").should("contain", "Austin Robertson");
        // Other admin-ui specs (CSV import) add July birthdays to the shared
        // database, so check the day order rather than which row comes first.
        cy.get("#reportResults tbody tr td:first-child").then(($days) => {
            const days = [...$days].map((td) => Number(td.textContent.trim()));
            expect(days).to.deep.equal([...days].sort((a, b) => a - b));
        });
        cy.get('#reportResults a[href$="/people/view/6"]').should("contain", "Constance Hart");
    });

    it("selecting classifications in the form filters the results", () => {
        cy.visit("/people/reports/birthdays?month=7");
        cy.get("#classification").should(($select) => {
            const ts = $select[0].tomselect;
            expect(ts, "TomSelect initialized on #classification").to.exist;
            ts.setValue(["1", "2", "5"]);
            expect(ts.getValue()).to.deep.equal(["1", "2", "5"]);
        });
        cy.get("#runReport").click();

        cy.url().should("include", "classification%5B%5D=1");
        cy.url().should("include", "classification%5B%5D=5");
        rows().should("have.length", 3);
        cy.get("#reportResults tbody").should("contain", "Constance Hart");
        cy.get("#reportResults tbody").should("contain", "Ruben Ray");
        cy.get("#reportResults tbody").should("contain", "Darren Campbell");
        cy.get("#reportResults tbody").should("not.contain", "Lorraine Diaz");
        cy.get("#reportResults tbody").should("not.contain", "Austin Robertson");
    });

    it("shows the classification placeholder only while no classification is chosen", () => {
        cy.visit("/people/reports/birthdays?month=7");
        cy.get("#classification + .ts-wrapper").should("not.have.class", "input-hidden");
        cy.get("#classification + .ts-wrapper input").should("have.attr", "placeholder", "All Classifications");

        cy.visit("/people/reports/birthdays?month=7&classification[]=1");
        cy.get("#classification + .ts-wrapper .item").should("contain", "Member");
        cy.get("#classification + .ts-wrapper").should("have.class", "input-hidden");
    });

    it("Unassigned selects people with no classification", () => {
        cy.visit("/people/reports/birthdays?month=7&classification[]=0");
        rows().should("have.length.at.least", 6);
        cy.get("#reportResults tbody").should("contain", "Austin Robertson");
        cy.get("#reportResults tbody").should("not.contain", "Constance Hart");
    });

    it("Wedding Anniversaries honours the classification filter", () => {
        cy.visit("/people/reports/wedding-anniversaries?month=7");
        rows().should("have.length", 3);
        cy.get("#reportResults tbody").should("contain", "Franklin Beck");
        cy.get("#reportResults tbody").should("contain", "Julie Beck");

        cy.visit("/people/reports/wedding-anniversaries?month=7&classification[]=2");
        rows().should("have.length", 1);
        cy.get("#reportResults tbody").should("contain", "Sherri Gordon");
    });

    it("Birthdays & Anniversaries applies the filter to both halves", () => {
        cy.visit("/people/reports/birthdays-anniversaries?month=7&classification[]=1&classification[]=2");
        rows().should("have.length", 3);
        cy.get("#reportResults tbody").should("contain", "Constance Hart");
        cy.get("#reportResults tbody").should("contain", "Ruben Ray");
        cy.get("#reportResults tbody").should("contain", "Sherri Gordon");
        cy.get("#reportResults tbody").should("contain", "Anniversary");
    });

    it("Person by Property lists the value column and filters by classification", () => {
        cy.visit("/people/reports/person-by-property?property=1&classification[]=0");
        // CSV import specs add unclassified people with this property too.
        rows().should("have.length.at.least", 1);
        cy.contains("#reportResults tbody tr", "Franklin Beck").should("contain", "N/A");
    });

    it("flags an inactive family in Missing People and includes the row in bulk follow-up", () => {
        const familyName = `Followup${Date.now()}`;
        cy.request("POST", "/api/public/register/family", {
            Name: familyName,
            Address1: "1 Followup Way",
            City: "Testville",
            State: "MI",
            Country: "US",
            Zip: "48201",
            people: [{ firstName: "Bea", lastName: familyName, gender: 1, role: 1, birthday: "01/15/1980" }],
        }).then(({ body }) => {
            followUpFamilyIds.push(body.Id);
            cy.setupAdminSession();
            cy.request("POST", `/api/family/${body.Id}/approve-review`);
            deactivateFamilyOnly(body.Id);
        });

        cy.request({ method: "DELETE", url: "/api/cart/", body: {} });
        cy.intercept("POST", "**/api/cart/").as("addMissingPeople");
        cy.visit("/people/reports/missing-people?events[]=3");
        rows().should("have.length.at.least", 100);
        cy.get("#reportResults tbody").should("not.contain", "Mark Smith");
        cy.contains("#reportResults tbody tr", `Bea ${familyName}`)
            .contains("This Family is Inactive")
            .should("be.visible");
        cy.contains("#reportResults tbody tr", "Franklin Beck").should("not.contain", "This Family is Inactive");

        cy.get("#printLabels").click();
        cy.get("#labelsModal").should("be.visible").within(() => {
            cy.get('input[name="groupbymode"][value="indiv"]').check();
            cy.get("#onlyfull").uncheck();
            cy.get("#filetype").select("CSV");
            cy.get("#labelsForm")
                .then(($form) => cy.downloadExport(`${$form.prop("action")}?${$form.serialize()}`))
                .its("body")
                .should("include", `Bea ${familyName}`)
                .and("include", "Franklin Beck")
                .and("not.include", "Mark Smith");
            cy.contains("button", "Cancel").click();
        });
        cy.get("#labelsModal").should("not.be.visible");

        rows().then(($rows) => {
            const displayedIds = [...$rows].map((row) => Number(row.dataset.personId));
            cy.get("#addAllToCart").click();
            cy.wait("@addMissingPeople").its("request.body.Persons").should("deep.equal", displayedIds);
            cy.request("/api/cart/").its("body.PeopleCart").should("have.members", displayedIds);
        });
        cy.request({ method: "DELETE", url: "/api/cart/", body: {} });
    });

    it("leaves deceased people out of Missing People", () => {
        const lastName = `Missing${Date.now()}`;
        const person = (FirstName, deceased) =>
            createPersonInEditor({ FirstName, LastName: lastName, Gender: 1, Classification: 1, ...(deceased ? { IsDeceased: true } : {}) }).then((id) => {
                followUpPeopleIds.push(id);
            });
        person("Living", false);
        person("Late", true);

        cy.setupAdminSession();
        cy.visit("/people/reports/missing-people?events[]=3");
        cy.contains("#reportResults tbody tr", `Living ${lastName}`).should("be.visible");
        cy.get("#reportResults tbody").should("not.contain", `Late ${lastName}`);
    });

    it("leaves deceased people out of Birthdays and the birthday half of Birthdays & Anniversaries", () => {
        const lastName = `Birthday${Date.now()}`;
        const person = (FirstName, deceased) =>
            createPersonInEditor({ FirstName, LastName: lastName, Gender: 1, Classification: 1, BirthMonth: 3, BirthDay: 9, ...(deceased ? { IsDeceased: true } : {}) }).then((id) => {
                followUpPeopleIds.push(id);
            });
        person("Living", false);
        person("Late", true);

        cy.setupAdminSession();
        ["birthdays", "birthdays-anniversaries"].forEach((slug) => {
            cy.visit(`/people/reports/${slug}?month=3&classification[]=1`);
            cy.contains("#reportResults tbody tr", `Living ${lastName}`).should("be.visible");
            cy.get("#reportResults tbody").should("not.contain", `Late ${lastName}`);
        });
    });

    it("reports without a required choice show the form and no results", () => {
        cy.visit("/people/reports/person-by-property");
        cy.get("#property").should("exist");
        cy.get("#reportResults").should("not.exist");
    });

    it("every report page renders without errors", () => {
        REPORTS.forEach((slug) => {
            cy.visit(`/people/reports/${slug}`);
            cy.get("body").should("not.contain", "Fatal error");
            cy.get("#reportFilters").should("exist");
        });
    });

    it("adds one row and then all rows to the cart", () => {
        cy.request({ method: "DELETE", url: "/api/cart/", body: {} });
        cy.intercept("POST", "**/api/cart/").as("addToCart");
        cy.visit("/people/reports/birthdays?month=7&classification[]=1&classification[]=2");
        rows().should("have.length", 2);

        cy.get("#reportResults tbody tr").first().find('[data-bs-toggle="dropdown"]').click();
        cy.get("#reportResults tbody tr").first().find(".dropdown-menu.show .AddToCart").click({ force: true });
        cy.wait("@addToCart").its("request.body.Persons").should("deep.equal", [6]);
        cy.request("/api/cart/").its("body.PeopleCart").should("deep.equal", [6]);

        cy.get("#addAllToCart").click();
        cy.wait("@addToCart").its("request.body.Persons").should("deep.equal", [6, 20]);
        cy.request("/api/cart/").its("body.PeopleCart").should("deep.equal", [6, 20]);

        cy.request({ method: "DELETE", url: "/api/cart/", body: {} });
    });

    it("downloads the current result as CSV", () => {
        cy.downloadExport("/people/reports/birthdays/csv?month=7&classification[]=1").then((response) => {
            expect(response.status).to.equal(200);
            expect(response.headers["content-type"]).to.include("text/csv");
            expect(response.headers["content-disposition"]).to.include("birthdays");
            const lines = response.body.trim().split(/\r?\n/);
            expect(lines[0]).to.equal("Day,Name");
            expect(lines).to.have.length(2);
            expect(lines[1]).to.include("Constance Hart");
        });
    });
});
