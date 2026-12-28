/// <reference types="cypress" />

describe("Verify family data group and cart selection (#14680)", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("renders group multi-select and cart filter controls on /people/verify", () => {
        cy.visit("/people/verify");
        cy.get('[data-cy="verify-group-select"]').should("exist");
        cy.get('[data-cy="verify-cart-checkbox"]').should("exist");
        cy.get("#verifyLettersLink")
            .should("have.attr", "href")
            .and("include", "/people/report/verify");
    });

    it("updates letters link and preview request when groups are selected", () => {
        cy.visit("/people/verify");
        cy.get('[data-cy="verify-group-select"] option').then(($options) => {
            if ($options.length === 0) {
                return;
            }
            const firstGroupId = $options.eq(0).val();
            cy.get('[data-cy="verify-group-select"]').select([firstGroupId]);
            cy.get("#verifyLettersLink")
                .should("have.attr", "href")
                .and("include", `groupIds%5B%5D=${firstGroupId}`);

            cy.request({
                url: `/api/families/verify-email-preview?groupIds[]=${firstGroupId}`,
                headers: { Accept: "application/json" },
            }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.body).to.have.property("recipientCount");
                expect(response.body).to.have.property("familiesWithoutEmail");
            });

            cy.request({
                url: `/people/report/verify?groupIds[]=${firstGroupId}`,
                encoding: "binary",
            }).then((response) => {
                expect(response.status).to.eq(200);
                expect(response.headers["content-type"]).to.eq("application/pdf");
                expect(response.body.slice(0, 5)).to.eq("%PDF-");
            });
        });
    });

    it("handles empty cart selection cleanly in preview API", () => {
        cy.request({
            url: "/api/families/verify-email-preview?cart=1",
            headers: { Accept: "application/json" },
        }).then((response) => {
            expect(response.status).to.eq(200);
            expect(response.body).to.have.property("recipientCount");
        });
    });
});
