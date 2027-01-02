/// <reference types="cypress" />

import { absoluteUrl } from "../../../support/urls";

// Seed: Natalie (43) and Rhonda (44) Diaz are in family 9.
describe("Gifts credited to a person (#9313)", () => {
    const date = "2024-09-09";
    const createdKeys = [];
    const createdPeople = [];
    const createdFamilies = [];
    let fyId;
    let check = 9313000;

    const payment = (extra = {}) => ({
        type: "Payment",
        iMethod: "CHECK",
        iCheckNo: String(check++),
        FamilyID: 9,
        Date: date,
        FYID: fyId,
        FundSplit: JSON.stringify([{ FundID: "1", Amount: 40, NonDeductible: 0, Comment: "" }]),
        ...extra,
    });
    const key = (k) => encodeURIComponent(k);
    const record = (body, status = 200) =>
        cy.makePrivateAdminAPICall("POST", "/api/payments/pledges", body, status).then(({ body: created }) => {
            if (status === 200) {
                createdKeys.push(created.groupKey);
            }
            return created;
        });
    const group = (k, status = 200) => cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${key(k)}`, null, status).its("body");
    const reattribute = (k, body, status = 200) => cy.makePrivateAdminAPICall("PATCH", `/api/payments/${key(k)}/attribution`, body, status);

    const createPerson = (lastName, familyId = null) => {
        cy.setupAdminSession();
        cy.visit("/people/person/new");
        cy.get("#FirstName").type("Giver");
        cy.get("#LastName").type(lastName);
        if (familyId !== null) {
            cy.get("#familyId").select(String(familyId), { force: true });
        }
        cy.get("button[name='PersonSubmit']").click();
        return cy
            .location("pathname")
            .should("match", /\/people\/view\/\d+/)
            .then((pathname) => {
                const id = Number(pathname.split("/").pop());
                createdPeople.push(id);
                return id;
            });
    };

    before(() => {
        cy.makePrivateAdminAPICall("GET", `/api/fiscalyear?date=${date}`, null, 200).then((resp) => {
            fyId = resp.body.fyId;
        });
    });

    beforeEach(() => cy.setupAdminSession());

    after(() => {
        createdKeys.forEach((k) => cy.makePrivateAdminAPICall("DELETE", `/api/payments/${key(k)}`, null, [200, 404]));
        cy.then(() => cy.cleanupPeople(createdPeople));
        cy.then(() => cy.cleanupFamilies(createdFamilies));
    });

    it("credits a gift to a person in their family, and an edit that does not say who gave keeps the person", () => {
        record(payment({ PersonID: 44 })).then(({ groupKey }) => {
            group(groupKey).should("include", { personId: 44, familyId: 9, personName: "Rhonda Diaz" });

            const { PersonID, ...withoutPerson } = payment({ iCheckNo: String(check++) });
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${key(groupKey)}`, withoutPerson, 200);
            group(groupKey).should("include", { personId: 44, familyId: 9 });

            cy.makePrivateAdminAPICall("PUT", `/api/payments/${key(groupKey)}`, payment({ PersonID: null }), 200);
            group(groupKey).should("include", { personId: null, familyId: 9 });
        });
    });

    it("keeps the recorded family when an edit clears the person without sending a family", () => {
        record(payment({ PersonID: 44 })).then(({ groupKey }) => {
            const { FamilyID, ...withoutFamily } = payment({ PersonID: null });
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${key(groupKey)}`, withoutFamily, 200);
            group(groupKey).should("include", { personId: null, familyId: 9 });
        });
    });

    it("refuses a person sent with another family, and an edit that moves a person's gift to another family", () => {
        record(payment({ PersonID: 44, FamilyID: 1 }), 400).its("message").should("eq", "The person giving is not in that family.");

        record(payment({ PersonID: 44 })).then(({ groupKey }) => {
            const { PersonID, ...withoutPerson } = payment({ FamilyID: 1 });
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${key(groupKey)}`, withoutPerson, 400)
                .its("body.message")
                .should("contain", "credited to a person");
        });
    });

    it("re-credits a group to a person, a family or no one, and keeps each change in the audit log", () => {
        record(payment()).then(({ groupKey }) => {
            reattribute(groupKey, { personId: 43 }).its("body").should("include", { personId: 43, familyId: 9 });
            reattribute(groupKey, { familyId: 1 }).its("body").should("include", { personId: null, familyId: 1 });
            reattribute(groupKey, {}).its("body").should("include", { personId: null, familyId: 0 });

            cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${key(groupKey)}/history`, null, 200).then(({ body: { history } }) => {
                const changes = history.filter((entry) => entry.action === "attribution.change");
                expect(changes).to.have.length(3);
                expect(changes[0].before[0]).to.include({ personId: null, familyId: 9 });
                expect(changes[0].after[0]).to.include({ personId: 43, familyId: 9 });
                expect(changes[2].after[0]).to.include({ personId: null, familyId: null });
            });

            reattribute(groupKey, { personId: 44, familyId: 1 }, 400);
            reattribute(groupKey, { personId: 999999 }, 400);
            reattribute("cash|0|0|1|1999-01-01", { personId: 44 }, 404);
            cy.makePrivateNoFinanceAPICall("PATCH", `/api/payments/${key(groupKey)}/attribution`, { personId: 44 }, 403);
        });
    });

    it("refuses a change that leaves a pledge credited to no one", () => {
        record({ ...payment({ iCheckNo: null }), type: "Pledge", iMethod: "CASH", schedule: "Monthly" }).then(({ groupKey }) => {
            reattribute(groupKey, {}, 400).its("body.message").should("equal", "Choose who made this pledge.");
            group(groupKey).should("include", { familyId: 9 });
        });
    });

    it("refuses a check number the giving person's family already used", () => {
        const number = String(check++);
        record(payment({ PersonID: 43, FamilyID: null, iCheckNo: number }));
        record(payment({ iCheckNo: number }), 400).its("message").should("contain", "already exists");
        record(payment({ FamilyID: null, PersonID: 44, iCheckNo: number }), 400).its("message").should("contain", "already exists");
        record(payment({ PersonID: 44 })).then(({ groupKey }) => {
            const { PersonID, ...keepsPerson } = payment({ FamilyID: null, iCheckNo: number });
            cy.makePrivateAdminAPICall("PUT", `/api/payments/${key(groupKey)}`, keepsPerson, 400)
                .its("body.message")
                .should("contain", "already exists");
        });
    });

    it("counts each donor family once on the finance dashboard, a person with no family once, and no anonymous gift", () => {
        const donors = () => {
            cy.setupAdminSession();
            cy.visit(`/finance/?fyid=${fyId}`);
            return cy.contains(".text-body-secondary", "Donor Families").siblings(".fw-medium").invoke("text").then((text) => Number(text.replace(/\D/g, "")));
        };
        createPerson(`Counted${Date.now()}`).then((loner) => {
            record(payment({ FamilyID: 9 }));
            donors().then((before) => {
                record(payment({ PersonID: 43 }));
                record(payment({ PersonID: loner, FamilyID: null }));
                record(payment({ PersonID: loner, FamilyID: null }));
                record(payment({ PersonID: null, FamilyID: null, iMethod: "CASH", iCheckNo: null })).then(({ groupKey: anonymous }) => {
                    donors().should("equal", before + 1);
                    reattribute(anonymous, { personId: loner });
                    donors().should("equal", before + 1);
                });
            });
        });
    });

    it("deletes a person with no family only after their gifts are credited elsewhere, and their family keeps gifts recorded in it", () => {
        createPerson(`NoFamily${Date.now()}`).then((loner) => {
            record(payment({ PersonID: loner, FamilyID: null })).then(({ groupKey: gift }) => {
                record({ ...payment({ PersonID: loner, FamilyID: null }), type: "Pledge", iMethod: "CASH", iCheckNo: null, schedule: "Monthly" }).then(
                    ({ groupKey: pledge }) => {
                        cy.makePrivateAdminAPICall("DELETE", `/api/person/${loner}`, null, 403)
                            .its("body.message")
                            .should("contain", "gifts recorded with no family");

                        reattribute(gift, { personId: 43 });
                        cy.makePrivateAdminAPICall("DELETE", `/api/person/${loner}`, null, 200);
                        group(pledge, 404);
                        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${key(pledge)}/history`, null, 200)
                            .its("body.history")
                            .then((history) => expect(history.at(-1).action).to.equal("attribution.person-deleted"));
                    },
                );
            });
        });

        createPerson(`InFamily${Date.now()}`, 9).then((member) => {
            record(payment({ PersonID: member })).then(({ groupKey }) => {
                cy.makePrivateAdminAPICall("DELETE", `/api/person/${member}`, null, 200);
                group(groupKey).should("include", { personId: null, familyId: 9 });
            });
        });
    });

    it("finds families and people to credit, and refuses a family-change move from the person's own family", () => {
        cy.makePrivateAdminAPICall("GET", "/api/payments/givers/search/Diaz", null, 200)
            .its("body.givers")
            .then((givers) => {
                expect(givers).to.deep.include({ type: "family", familyId: 9, personId: null, envelopeMatch: false, text: givers.find((giver) => giver.type === "family" && giver.familyId === 9).text });
                expect(givers.filter((giver) => giver.type === "person" && giver.familyId === 9).map((giver) => giver.personId)).to.include.members([43, 44]);
            });
        cy.makePrivateAdminAPICall("GET", `/api/payments/givers/search/${encodeURIComponent("Rhonda Diaz")}`, null, 200)
            .its("body.givers")
            .then((givers) => expect(givers.filter((giver) => giver.type === "person").map((giver) => giver.personId)).to.deep.equal([44]));
        cy.makePrivateAdminAPICall("POST", "/api/payments/person/44/family-change", { fromFamilyId: 9, toFamilyId: 9 }, 400);
        cy.makePrivateAdminAPICall("GET", "/api/payments/person/44/family-change", null, 200)
            .its("body")
            .should("deep.include", { currentFamily: { familyId: 9, name: "Diaz" } });
        cy.makePrivateNoFinanceAPICall("GET", "/api/payments/person/44/list", null, 403);
    });

    it("refuses the giver search and the family-change move to a user without Finance", () => {
        cy.makePrivateNoFinanceAPICall("GET", "/api/payments/givers/search/Diaz", null, 403);
        cy.makePrivateNoFinanceAPICall("GET", "/api/payments/person/44/family-change", null, 403);
        cy.makePrivateNoFinanceAPICall("POST", "/api/payments/person/44/family-change", { fromFamilyId: 9, toFamilyId: 1 }, 403);
        cy.makePrivateAdminAPICall("GET", "/api/payments/person/44/family-change", null, 200)
            .its("body.currentFamily.familyId")
            .should("eq", 9);
    });

    it("keeps a moved giver's gift in the family it was recorded in when an edit names the same person", () => {
        createPerson(`Moved${Date.now()}`, 9).then((mover) => {
            const number = String(check++);
            record(payment({ iCheckNo: number }));
            record(payment({ PersonID: mover })).then(({ groupKey }) => {
                cy.setupAdminSession();
                cy.visit(`/people/person/${mover}/edit`);
                cy.get("#familyId").select("1", { force: true });
                cy.get("button[name='PersonSubmit']").click();
                cy.location("pathname").should("match", /\/people\/view\/\d+/);

                const edit = (extra, status) =>
                    cy.makePrivateAdminAPICall("PUT", `/api/payments/${key(groupKey)}`, payment({ PersonID: mover, FamilyID: null, ...extra }), status);
                edit({}, 200);
                group(groupKey).should("include", { personId: mover, familyId: 9 });
                edit({ iCheckNo: number }, 400).its("body.message").should("contain", "already exists");
                edit({ FamilyID: 1 }, 200);
                group(groupKey).should("include", { personId: mover, familyId: 1 });
            });
        });
    });

    it("marks a deactivated family and its people as Inactive in the giver search", () => {
        const name = `Dormant${Date.now()}`;
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(name);
        cy.get('input[name="FirstName1"]').type("Sleeper");
        cy.get('select[name="Classification1"]').select("1", { force: true });
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname")
            .should("match", /\/people\/family\/\d+$/)
            .then((pathname) => {
                const familyId = Number(pathname.split("/").pop());
                createdFamilies.push(familyId);
                cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/activate/false`, null, 200);
                cy.makePrivateAdminAPICall("GET", `/api/payments/givers/search/${name}`, null, 200)
                    .its("body.givers")
                    .then((givers) => {
                        expect(givers.find((giver) => giver.type === "family").text).to.contain("(Inactive)");
                        expect(givers.find((giver) => giver.type === "person").text).to.contain(`(${name}, Inactive)`);
                    });
            });
    });

    it("refuses to move gifts onto a family that does not exist", () => {
        cy.makePrivateAdminAPICall("POST", "/api/family/9/donations/move", { targetFamilyId: 999999 }, 404)
            .its("body.message")
            .should("eq", "Target family not found");
    });

    // Holds the family row and deletes it once the move is waiting on that lock.
    it("refuses to move gifts onto a family that is removed while the move waits", () => {
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(`LockSrc${Date.now()}`);
        cy.get('input[name="FirstName1"]').type("Locked");
        cy.get('select[name="Classification1"]').select("1", { force: true });
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname")
            .should("include", "/people/family/")
            .then((pathname) => {
                const familyId = Number(pathname.split("/").pop());
                createdFamilies.push(familyId);
                record(payment({ FamilyID: familyId })).then(({ groupKey }) => {
                    cy.readEnv("admin.api.key").then((apiKey) => {
                        cy.task("familyRow:deleteWhileRequestWaits", {
                            url: absoluteUrl(`/api/family/${familyId}/donations/move`),
                            method: "POST",
                            headers: {
                                "X-API-Key": apiKey,
                                Accept: "application/json",
                                "Content-Type": "application/json",
                            },
                            body: '{"targetFamilyId":FAMILY_ID}',
                        }).then((result) => {
                            expect(result.status, result.body).to.equal(404);
                            expect(result.body).to.include("Target family not found");
                            group(groupKey).should("include", { familyId });
                        });
                    });
                });
            });
    });

    it("moves a merged family's gifts to the family it merges into, keeping who gave them", () => {
        cy.visit("/people/family/new");
        cy.get("#FamilyName").type(`Merging${Date.now()}`);
        cy.get('input[name="FirstName1"]').type("Mergee");
        cy.get('select[name="Classification1"]').select("1", { force: true });
        cy.get('button[name="FamilySubmit"]').click();
        cy.location("pathname")
            .should("match", /\/people\/family\/\d+$/)
            .then((pathname) => {
                const familyId = Number(pathname.split("/").pop());
                createdFamilies.push(familyId);
                cy.get('a[href*="/people/view/"]').filter(':contains("Mergee")').first().invoke("attr", "href").then((href) => {
                    const memberId = Number(href.split("/").pop());
                    record(payment({ PersonID: memberId, FamilyID: familyId })).then(({ groupKey }) => {
                        cy.makePrivateAdminAPICall("POST", `/api/family/${familyId}/donations/move`, { targetFamilyId: 9 }, 200)
                            .its("body.movedCount")
                            .should("eq", 1);
                        group(groupKey).should("include", { personId: memberId, familyId: 9 });
                        cy.makePrivateAdminAPICall("GET", `/api/payments/pledges/${key(groupKey)}/history`, null, 200)
                            .its("body.history")
                            .then((history) => expect(history.at(-1).action).to.equal("attribution.family-merge"));
                    });
                });
            });
    });
});
