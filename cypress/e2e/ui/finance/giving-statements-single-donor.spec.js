/// <reference types="cypress" />

describe("Giving statements single donor across families (#13439)", () => {
    const donorFirst = "Moved";
    const familyIds = [];
    const personIds = [];
    const groupKeys = [];
    let modeBefore;

    const createFamily = (name, headFirst, headLast) =>
        cy.request({
            method: "POST",
            url: "/api/public/register/family",
            body: {
                Name: name,
                Address1: "100 Main St",
                City: "Springfield",
                State: "IL",
                Country: "United States",
                Zip: "62701",
                people: [{ firstName: headFirst, lastName: headLast, gender: 1, role: 1 }],
            },
        }).then((resp) => {
            expect(resp.status).to.eq(200);
            const id = resp.body.Id;
            familyIds.push(id);
            return cy.makePrivateAdminAPICall("POST", `/api/family/${id}/approve-review`, null, 200).then(() => id);
        });

    const recordGift = (personId, familyId, amount, date) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", {
            type: "Payment",
            iMethod: "CASH",
            Date: date,
            FamilyID: familyId,
            PersonID: personId,
            FYID: 29,
            FundSplit: JSON.stringify([{ FundID: "1", Amount: amount, NonDeductible: 0, Comment: "" }]),
        }, 200).then(({ body }) => {
            groupKeys.push(body.groupKey);
        });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        if (modeBefore !== undefined) {
            cy.restoreSystemConfig("sGivingStatementMode", modeBefore);
        }
        groupKeys.forEach((key) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key}`, null, [200, 404]));
        personIds.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/person/${id}`, null, [200, 404]));
        familyIds.forEach((id) => cy.makePrivateAdminAPICall("DELETE", `/api/family/${id}?deleteMembers=true`, null, [200, 404]));
    });

    it("combines one donor's credited gifts across two families into one individual statement", () => {
        const suffix = Date.now();
        const donorLast = `Donor${suffix}`;
        cy.getSystemConfig("sGivingStatementMode").then((val) => {
            modeBefore ??= val;
        });
        cy.setSystemConfig("sGivingStatementMode", "household");

        let familyA;
        let familyB;
        let personId;

        createFamily(`FirstHouse${suffix}`, donorFirst, donorLast).then((id) => {
            familyA = id;
            return cy.makePrivateAdminAPICall("GET", `/api/persons/search/${donorLast}`, null, 200);
        }).then(({ body }) => {
            personId = Number(body[0].objid);
            personIds.push(personId);
            return createFamily(`SecondHouse${suffix}`, "Other", `Head${suffix}`);
        }).then((id) => {
            familyB = id;
            return recordGift(personId, familyA, 40, "2025-03-10");
        }).then(() => {
            // Move donor into Family B through the person editor form.
            cy.visit(`/people/person/${personId}/edit`);
            cy.tomSelectByValue("#familyId", String(familyB));
            cy.get('button[name="PersonSubmit"]').click();
            cy.location("pathname").should("include", `/people/view/${personId}`);
        }).then(() => {
            return recordGift(personId, familyB, 60, "2025-09-15");
        }).then(() => {
            cy.visit("/finance/reports/giving-statements");
            cy.get("#DateStart").invoke("val", "2025-01-01");
            cy.get("#DateEnd").invoke("val", "2025-12-31");
            cy.get("#personId").select(String(personId));
            cy.get("#previewReport").click();

            cy.get("#givingPreviewModal").should("be.visible");
            cy.get("#modalStatements").should("have.text", "1");
            cy.get("#modalGifts").should("have.text", "2");
            cy.get("#modalTotal").should("contain.text", "100.00");

            cy.request(`/finance/reports/giving-statements/download?DateStart=2025-01-01&DateEnd=2025-12-31&personId=${personId}&output=csv`)
                .then((resp) => {
                    expect(resp.status).to.eq(200);
                    expect(resp.body).to.include("40.00");
                    expect(resp.body).to.include("60.00");
                });

            // Family B alone misses the earlier gift recorded under Family A.
            cy.request(`/finance/reports/giving-statements/download?DateStart=2025-01-01&DateEnd=2025-12-31&familyId=${familyB}&output=csv`)
                .then((resp) => {
                    expect(resp.status).to.eq(200);
                    expect(resp.body).to.include("60.00");
                    expect(resp.body).to.not.include("40.00");
                });
        });
    });

    it("keeps an explicitly selected deceased donor as the statement recipient (#14284)", () => {
        const suffix = Date.now();
        const donorLast = `Deceased${suffix}`;
        cy.getSystemConfig("sGivingStatementMode").then((val) => {
            modeBefore ??= val;
        });
        cy.setSystemConfig("sGivingStatementMode", "individual");

        let familyA;
        let familyB;
        let personId;

        createFamily(`DeceasedHouseA${suffix}`, "Eleanor", donorLast)
            .then((id) => {
                familyA = id;
                return cy.makePrivateAdminAPICall("GET", `/api/persons/search/${donorLast}`, null, 200);
            })
            .then(({ body }) => {
                personId = Number(body[0].objid);
                personIds.push(personId);
                return createFamily(`DeceasedHouseB${suffix}`, "Living", `Head${suffix}`);
            })
            .then((id) => {
                familyB = id;
                return recordGift(personId, familyA, 45, "2025-04-10");
            })
            .then(() => {
                // Move donor into Family B before recording the second gift under Family B.
                cy.visit(`/people/person/${personId}/edit`);
                cy.tomSelectByValue("#familyId", String(familyB));
                cy.get('button[name="PersonSubmit"]').click();
                cy.location("pathname").should("include", `/people/view/${personId}`);
            })
            .then(() => recordGift(personId, familyB, 55, "2025-08-10"))
            .then(() => {
                // Mark the donor deceased through the person editor form.
                cy.visit(`/people/person/${personId}/edit`);
                cy.get("#IsDeceased").check();
                cy.get("#DateDeceased").clear().type("2025-09-01");
                cy.get('button[name="PersonSubmit"]').click();
                cy.location("pathname").should("include", `/people/view/${personId}`);
            })
            .then(() => {
                cy.request(`/finance/reports/giving-statements/download?DateStart=2025-01-01&DateEnd=2025-12-31&personId=${personId}&output=csv`)
                    .then((resp) => {
                        expect(resp.status).to.eq(200);
                        expect(resp.body).to.include("45.00");
                        expect(resp.body).to.include("55.00");
                        expect(resp.body).to.include(donorLast);
                        expect(resp.body).to.not.include(`Head${suffix}`);
                    });
            });
    });
});
