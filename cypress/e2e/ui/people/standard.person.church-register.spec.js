/// <reference types="cypress" />

describe("Church secretary records a wedding in the register and prints the year's register", () => {
    const lastName = `Registerui${Date.now()}`;
    let familyId;
    let brideId;
    let groomId;

    const entries = (personId) => cy.request(`/api/person/${personId}/register`).its("body.entries");

    before(() => {
        cy.makePrivateAdminAPICall("POST", "/api/families", {
            family: { name: lastName },
            members: [
                { firstName: "Hannah", lastName, roleId: 1, gender: 2 },
                { firstName: "Elkanah", lastName, roleId: 2, gender: 1 },
            ],
        }, 201).then(({ body }) => {
            familyId = body.family.id;
        });
        cy.makePrivateAdminAPICall("GET", `/api/persons/search/${lastName}`, null, 200).then(({ body }) => {
            brideId = Number(body.find((p) => p.text.startsWith("Hannah")).objid);
            groomId = Number(body.find((p) => p.text.startsWith("Elkanah")).objid);
        });
    });

    after(() => {
        for (const personId of [brideId, groomId].filter(Boolean)) {
            cy.makePrivateAdminAPICall("GET", `/api/person/${personId}/register`, null, 200).then(({ body }) => {
                for (const entry of body.entries) {
                    cy.makePrivateAdminAPICall("DELETE", `/api/person/${personId}/register/${entry.id}`, null, [200, 404]);
                }
            });
        }
        cy.then(() => familyId && cy.cleanupFamilies([familyId]));
    });

    beforeEach(() => cy.setupStandardSession());

    it("records the marriage once, sees it on both spouses and in the printed register, corrects it and removes it", () => {
        cy.visit(`/people/view/${brideId}`);
        cy.get("#register-list").should("contain", "No register entries");
        cy.get("#register-add").click();
        cy.get("#register-entry-modal").should("be.visible");
        cy.get("#register-entry-partner-row").should("not.be.visible");
        cy.get("#register-entry-type").select("Marriage");
        cy.get("#register-entry-partner-row").should("be.visible");
        cy.get("#register-entry-date").type("2018-09-08");
        cy.get("#register-entry-partner-ts-control").type(lastName.slice(0, 12));
        cy.get(`.ts-dropdown .option[data-value="${groomId}"]`).should("be.visible").click();
        cy.get("#register-entry-officiant-name").type("Rev. Eli Shiloh");
        cy.get("#register-entry-place").type("St. Mark's chapel");
        cy.get("#register-entry-volume").type("7");
        cy.get("#register-entry-page").type("31");
        cy.get("#register-entry-number").type("118");
        cy.get("#register-entry-form").submit();

        cy.get("#register-entry-modal").should("not.be.visible");
        cy.get("#register-notices .alert-success").should("contain", "wedding date was blank");
        cy.get("#register-list").contains("Marriage").closest(".list-group-item").within(() => {
            cy.contains(`Elkanah ${lastName}`).should("have.attr", "href").and("include", `/people/view/${groomId}`);
            cy.contains("Rev. Eli Shiloh");
            cy.contains("Vol. 7, p. 31, no. 118");
        });

        cy.visit(`/people/view/${groomId}`);
        cy.get("#register-list").contains("Marriage").closest(".list-group-item").contains(`Hannah ${lastName}`);

        cy.visit("/people/register?year=2018&type=4");
        cy.get(".page-title").should("contain", "Marriage Register 2018");
        cy.get('#register-counts [data-type-id="4"] [data-cy="register-count"]').invoke("text").then((count) => expect(Number(count)).to.be.at.least(1));
        cy.get("#register-table").contains("tr", `Hannah ${lastName}`).within(() => {
            cy.contains(`Elkanah ${lastName}`);
            cy.contains("Vol. 7, p. 31, no. 118");
        });
        cy.window().then((win) => cy.stub(win, "print").as("print"));
        cy.get("#register-print").click();
        cy.get("@print").should("have.been.calledOnce");

        cy.get("#register-type").select("Funeral");
        cy.get("#register-filter").submit();
        cy.get("#register-table").should("not.contain", `Hannah ${lastName}`);

        cy.visit(`/people/view/${groomId}`);
        cy.get("#register-list .register-entry-edit").click();
        cy.get("#register-entry-type").should("be.disabled");
        cy.get("#register-entry-partner-row").should("not.be.visible");
        cy.get("#register-entry-date").clear().type("2018-09-15");
        cy.get("#register-entry-form").submit();
        cy.get("#register-notices .alert-warning").should("contain", "was not changed");
        entries(brideId).then((list) => {
            expect(list).to.have.length(1);
            expect(list[0]).to.include({ date: "2018-09-15", partnerId: groomId, officiantName: "Rev. Eli Shiloh", place: "St. Mark's chapel" });
        });

        cy.reload();
        cy.get("#register-list .register-entry-remove").click();
        cy.get(".bootbox-confirm").should("be.visible").find(".bootbox-accept").click();
        cy.get("#register-list").should("contain", "No register entries");
        entries(brideId).should("have.length", 0);
    });
});

describe("Church register without the register permissions", () => {
    beforeEach(() => {
        cy.clearCookies();
        cy.visit("session/begin");
        cy.get("input[name=User]").type("noperm.user");
        cy.get("input[name=Password]").type("changeme{enter}");
        cy.url({ timeout: 10000 }).should("not.include", "/session/begin");
    });

    it("refuses the register page and offers no way to add an entry", () => {
        cy.visit("people/register");
        cy.url().should("match", /\/system\/access-denied\?role=people\.register\.read$/);
        cy.contains("Open and print the church register").should("be.visible");
        cy.get("a[href$='people/register']").should("not.exist");
        cy.visit("people/view/1");
        cy.get("#register-card").should("exist");
        cy.get("#register-add").should("not.exist");
    });
});
