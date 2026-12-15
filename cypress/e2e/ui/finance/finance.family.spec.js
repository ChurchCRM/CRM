/// <reference types="cypress" />

describe("Finance Family", () => {
    const createdKeys = [];

    beforeEach(() => {
        cy.setupAdminSession();
    });

    after(() => {
        createdKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${encodeURIComponent(key)}`, null, [200, 404]));
    });

    it("View a Family with Giving History section", () => {
        // Intercept the pledge API so we can wait for the initial load
        cy.intercept("GET", "**/api/payments/family/1/list*fyid=*").as("pledgeLoad");
        cy.visit("people/family/1#giving-history");
        // Page title is family name, subtitle has "Family Profile"
        cy.contains("Campbell");
        cy.contains("Family Profile");
        cy.contains("Darren Campbell");

        // Finance section should be visible with pill filters
        cy.contains("Giving History");
        cy.get(".pledge-type-pill").should("have.length", 3);
        // FY pills: at minimum All Time + current FY pill (may include historical years too)
        cy.get(".pledge-fy-pill").should("have.length.at.least", 2);

        // Table should load with data
        cy.get("#pledge-payment-v2-table").should("be.visible");
        cy.wait("@pledgeLoad");

        // Default FY filter (current FY) hides older data — "Music Ministry" should NOT be visible
        cy.contains("Music Ministry").should("not.exist");

        // Click "All Time" pill to reveal all records (server-side reload)
        cy.intercept("GET", "**/api/payments/family/1/list*fyid=*").as("pledgeAllTime");
        cy.get(".pledge-fy-pill[data-fy='0']").click();
        cy.wait("@pledgeAllTime");
        cy.get(".pledge-fy-pill.active").should("contain", "All Time");
        cy.contains("Music Ministry").should("be.visible");

        // Test type filter pills (still client-side column search)
        cy.get(".pledge-type-pill[data-filter='Pledge']").click();
        cy.get(".pledge-type-pill.active").should("contain", "Pledges");

        cy.get(".pledge-type-pill[data-filter='']").click();
        cy.get(".pledge-type-pill.active").should("contain", "All");
    });

    it("View another Family with finance data", () => {
        cy.intercept("GET", "**/api/payments/family/20/list*fyid=*").as("pledgeLoad");
        cy.visit("people/family/20#giving-history");
        cy.contains("Black");
        cy.contains("Family Profile");

        // Wait for finance section and table to be ready
        cy.contains("Giving History");
        cy.get("#pledge-payment-v2-table").should("be.visible");
        cy.wait("@pledgeLoad");

        // Default FY filter (current FY) hides older data
        cy.contains("New Building Fund").should("not.exist");

        // Click "All Time" to reveal all records (server-side reload)
        cy.intercept("GET", "**/api/payments/family/20/list*fyid=*").as("pledgeAllTime");
        cy.get(".pledge-fy-pill[data-fy='0']").click();
        cy.wait("@pledgeAllTime");
        cy.get(".pledge-fy-pill.active").should("contain", "All Time");
        cy.contains("New Building Fund").should("be.visible");
    });

    it("lists a family's giving newest first", () => {
        const pay = (date, personId) =>
            cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then(({ body: { fyId } }) =>
                cy
                    .makePrivateAdminAPICall(
                        "POST",
                        "/api/payments/pledges",
                        {
                            type: "Payment",
                            iMethod: "CASH",
                            FamilyID: 9,
                            PersonID: personId,
                            Date: date,
                            FYID: fyId,
                            FundSplit: JSON.stringify([{ FundID: "1", Amount: 12, NonDeductible: 0, Comment: "" }]),
                        },
                        200,
                    )
                    .then(({ body }) => createdKeys.push(body.groupKey)),
            );
        pay("2019-05-01", 44);
        pay("2019-06-01", null);

        cy.intercept("GET", "**/api/payments/family/9/list*fyid=0*").as("pledgeAllTime");
        cy.visit("/people/family/9?fyid=0#giving-history");
        cy.wait("@pledgeAllTime");
        cy.get("#pledge-payment-v2-table tbody tr")
            .should("have.length.greaterThan", 1)
            .then((rows) => {
                const dates = [...rows].map((row) => row.textContent.match(/\d{4}-\d{2}-\d{2}/)?.[0]);
                expect(dates).to.include.members(["2019-05-01", "2019-06-01"]);
                expect(dates).to.deep.equal([...dates].sort().reverse());
            });
    });
});
