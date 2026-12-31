/// <reference types="cypress" />

describe("Self Registrations review page", () => {
    const created = { persons: [], families: [] };
    const unique = (prefix) => `${prefix}${Date.now()}${Math.floor(Math.random() * 1000)}`;

    const registerPerson = (lastName = unique("PendingUi")) =>
        cy
            .request({
                method: "POST",
                url: "/api/public/register/person",
                body: { firstName: "Cypress", lastName, email: "pending-ui@example.com", gender: 1 },
            })
            .then((resp) => {
                created.persons.push(resp.body.Id);
                return { id: resp.body.Id, lastName };
            });

    const registerFamily = (name = unique("PendingFamUi")) =>
        cy
            .request({
                method: "POST",
                url: "/api/public/register/family",
                body: {
                    Name: name,
                    Address1: "1 Review St",
                    Address2: "",
                    City: "Testville",
                    State: "TS",
                    Country: "US",
                    Zip: "12345",
                    HomePhone: "(555) 123-4567",
                    Email: "pendingfam-ui@example.com",
                    people: [
                        {
                            firstName: "Fam",
                            lastName: "Member",
                            gender: 1,
                            role: 1,
                            email: "member-ui@example.com",
                            cellPhone: "",
                            homePhone: "",
                            workPhone: "",
                            birthday: "01/15/1980",
                            hideAge: false,
                        },
                    ],
                },
            })
            .then((resp) => {
                created.families.push(resp.body.Id);
                return { id: resp.body.Id, name };
            });

    const row = (text) => cy.get("#selfRegistrations tbody tr", { timeout: 10000 }).contains("tr", text);

    beforeEach(() => cy.expireSignInThrottle("public-register.ip"));

    // The cleanup helpers clear any history the guard would refuse (#10485)
    // and check each record is gone.
    after(() => {
        cy.cleanupPeople(created.persons);
        cy.cleanupFamilies(created.families);
    });

    describe("Navigation", () => {
        beforeEach(() => cy.setupAdminSession());

        it("shows a pending-registrations card on the home dashboard when registrations are waiting", () => {
            registerPerson();
            cy.visit("people/dashboard");
            cy.get("#selfRegisterDashboardCard").should("be.visible").and("have.attr", "href").and("include", "/people/self-register");
            cy.get("#selfRegisterDashboardCount", { timeout: 10000 }).should("not.have.text", "0");
        });

        it("shows a pending badge in the menu when registrations are waiting", () => {
            registerPerson();
            cy.visit("people/dashboard");
            cy.get("#selfRegisterPending", { timeout: 10000 }).should("not.have.class", "d-none");
        });
    });

    describe("Status and counters", () => {
        beforeEach(() => cy.setupAdminSession());

        it("shows the registration status, a Feature Toggles link and the counters", () => {
            cy.visit("people/self-register");
            cy.contains(".alert", "Self-registration is enabled");
            cy.contains(".alert a", "Feature Toggles").should("have.attr", "href").and("include", "/admin/system/feature-toggles");
            cy.contains(".card-sm", "Pending review");
            cy.contains(".card-sm", "Approved");
            cy.contains(".card-sm", "Total registrations");
        });
    });

    describe("Pending list", () => {
        beforeEach(() => cy.setupAdminSession());

        it("groups pending registrations by month and shows the registration date", () => {
            registerPerson().then(({ lastName }) => {
                cy.visit("people/self-register");
                row(lastName);
                cy.getSystemConfig("sTimeZone").then((value) => {
                    const timeZone = value || "America/Detroit";
                    const month = new Date().toLocaleString("en-US", { month: "long", year: "numeric", timeZone });
                    cy.get("#selfRegistrations tr.month-group").should("contain", month);
                });
                row(lastName).find("td").eq(4).invoke("text").should("match", /\d{4}/);
            });
        });

        it("shows a pending family's member names, address, contact and age", () => {
            registerFamily().then(({ name }) => {
                cy.visit("people/self-register");
                row(name).should("contain", "Fam").and("contain", "1 Review St").and("contain", "member-ui@example.com");
                // Registered moments ago; a run that crosses midnight renders "Yesterday" instead of "Today".
                row(name).invoke("text").should("match", /Today|Yesterday/);
            });
        });

        it("lists a pending family and not an approved one", () => {
            registerFamily().then(({ id, name }) => {
                cy.visit("people/self-register");
                row(name).should("exist");
                cy.makePrivateAdminAPICall("POST", `/api/family/${id}/approve-review`, null, 200);
                cy.visit("people/self-register");
                cy.get("#selfRegistrations tbody").should("not.contain", name);
            });
        });
    });

    describe("Selecting and approving", () => {
        beforeEach(() => cy.setupAdminSession());

        it("enables Approve selected only while rows are ticked", () => {
            registerPerson().then(({ lastName }) => {
                cy.visit("people/self-register");
                cy.get("#approveSelected").should("be.disabled");
                row(lastName).find(".row-select").check();
                cy.get("#approveSelected").should("not.be.disabled");
                cy.get("#selectedCount").should("have.text", "1");
                row(lastName).find(".row-select").uncheck();
                cy.get("#approveSelected").should("be.disabled");
            });
        });

        it("select-all and month checkboxes tick every row", () => {
            registerPerson();
            registerPerson();
            cy.visit("people/self-register");
            cy.get("#selfRegistrations .row-select").should("have.length.at.least", 2);
            cy.get("#selectAll").check();
            cy.get("#selfRegistrations .row-select:not(:checked)").should("have.length", 0);
            cy.get("#selectAll").uncheck();
            cy.get("#selfRegistrations .row-select:checked").should("have.length", 0);
            cy.get("#selfRegistrations .month-select").first().check();
            cy.get("#selfRegistrations .row-select:checked").should("have.length.at.least", 1);
        });

        it("approves several selected registrations in one request", () => {
            registerPerson().then(({ lastName: first }) => {
                registerPerson().then(({ lastName: second }) => {
                    cy.intercept("POST", "**/api/persons/self-register/approve").as("batchApprove");
                    cy.visit("people/self-register");
                    row(first).find(".row-select").check();
                    row(second).find(".row-select").check();
                    cy.get("#approveSelected").click();
                    cy.wait("@batchApprove").its("response.statusCode").should("eq", 200);
                    cy.get("#selfRegistrations tbody").should("not.contain", first).and("not.contain", second);
                });
            });
        });

        it("approves one registration from its row menu", () => {
            registerPerson().then(({ lastName }) => {
                cy.intercept("POST", "**/approve-review").as("approveOne");
                cy.visit("people/self-register");
                cy.get("#selfRegPending").invoke("text").then((pendingBefore) => {
                    cy.get("#selfRegApproved").invoke("text").then((approvedBefore) => {
                        row(lastName).find('[data-bs-toggle="dropdown"]').click();
                        cy.get(".dropdown-menu.show .approve-review").click();
                        cy.wait("@approveOne").its("response.statusCode").should("eq", 200);
                        cy.get("#selfRegistrations tbody").should("not.contain", lastName);
                        cy.get("#selfRegPending").should(($el) => expect(Number($el.text())).to.eq(Number(pendingBefore) - 1));
                        cy.get("#selfRegApproved").should(($el) => expect(Number($el.text())).to.eq(Number(approvedBefore) + 1));
                    });
                });
            });
        });

        it("warns when nobody in an approved family can sign in to the member portal", () => {
            let savedMemberSignIn;
            cy.getSystemConfig("bMemberSignIn").then((value) => {
                savedMemberSignIn = value;
            });
            cy.setSystemConfig("bMemberSignIn", "0");
            registerFamily().then(({ name }) => {
                cy.intercept("POST", "**/approve-review").as("approveFamily");
                cy.visit("people/self-register");
                row(name).find('[data-bs-toggle="dropdown"]').click();
                cy.get(".dropdown-menu.show .approve-review").click();
                cy.wait("@approveFamily").its("response.body.invited").should("eq", false);
                cy.get(".bootbox")
                    .should("contain", "no invitation was sent")
                    .and("contain", "Member sign-in is off")
                    .and("contain", "Admin → Member Portal");
                cy.get("#selfRegistrations tbody").should("not.contain", name);
            });
            cy.then(() => cy.restoreSystemConfig("bMemberSignIn", savedMemberSignIn));
        });
    });

    describe("Pending badges elsewhere", () => {
        beforeEach(() => cy.setupAdminSession());

        it("marks a pending person in the person list and view, and clears it on approval", () => {
            registerPerson().then(({ id, lastName }) => {
                cy.visit("people/list");
                cy.get(".dt-search input").first().type(lastName);
                cy.get("#members tbody", { timeout: 15000 }).should("contain", lastName).and("contain", "Pending review");

                cy.visit(`people/view/${id}`);
                cy.contains("Pending review");

                cy.makePrivateAdminAPICall("POST", `/api/person/${id}/approve-review`, null, 200);
                cy.visit(`people/view/${id}`);
                cy.contains(".badge", "Pending review").should("not.exist");
            });
        });

        it("marks a pending family in the family list and view", () => {
            registerFamily().then(({ id, name }) => {
                cy.visit("people/family");
                cy.get(".dt-search input").first().type(name);
                cy.get("#families tbody", { timeout: 15000 }).should("contain", name).and("contain", "Pending review");

                cy.visit(`people/family/${id}`);
                cy.get("#family-profile-header").contains(".badge", "Pending review");
            });
        });

        it("does not mark staff-created people as pending", () => {
            cy.visit("people/family/1");
            cy.get("#family-profile-header").contains(".badge", "Pending review").should("not.exist");
        });
    });
});

describe("Self Registrations review page without EditRecords", () => {
    const login = () => {
        cy.clearCookies();
        cy.visit("session/begin");
        cy.get("input[name=User]").type("noperm.user");
        cy.get("input[name=Password]").type("changeme{enter}");
        cy.url({ timeout: 10000 }).should("not.include", "/session/begin");
    };

    beforeEach(login);

    it("can read the page but gets no selection or approve controls", () => {
        cy.visit("people/self-register");
        cy.contains(".card-sm", "Pending review");
        cy.get("#selfRegistrations").should("exist");
        cy.get(".row-select").should("not.exist");
        cy.get("#selectAll").should("not.exist");
        cy.get("#bulkBar").should("have.class", "d-none");
        cy.get(".approve-review").should("not.exist");
        cy.contains(".alert a", "Feature Toggles").should("not.exist");
    });

    it("does not show the review action on the home dashboard", () => {
        cy.visit("people/dashboard");
        cy.get("#selfRegisterDashboardCard").should("not.exist");
    });
});
