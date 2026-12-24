/// <reference types="cypress" />

const PERSON_EDITOR = "/admin/people/custom-fields";
const FAMILY_EDITOR = "/admin/people/family-custom-fields";

// gh #12229: at phone width the fields table scrolls inside its card, inputs keep a usable width,
// and the row action menu stays reachable.
const checkFieldsTableOnPhone = () => {
    cy.get(".custom-fields-table").closest(".table-responsive").as("wrapper");
    cy.get("@wrapper").then(($wrapper) => {
        const card = $wrapper.closest(".card")[0].getBoundingClientRect();
        const wrapper = $wrapper[0].getBoundingClientRect();
        expect(wrapper.right).to.be.at.most(card.right + 1);
        expect($wrapper[0].scrollWidth).to.be.greaterThan($wrapper[0].clientWidth);
    });
    cy.get(".custom-fields-table tbody input[type='text']").first().invoke("outerWidth").should("be.gte", 150);
    cy.get(".custom-fields-table tbody [data-bs-toggle='dropdown']").first().scrollIntoView().should("be.visible").click();
    cy.get(".custom-fields-table tbody .dropdown-menu.show").should("be.visible");
};

[
    { recordType: "person", label: "Person", page: PERSON_EDITOR, listMode: "custom" },
    { recordType: "family", label: "Family", page: FAMILY_EDITOR, listMode: "famcustom" },
].forEach(({ recordType, label, page, listMode }) => {
    describe(`${label} Custom Fields`, () => {
        const groupFieldName = `Cypress ${recordType} Mentor ${Date.now()}`;
        const listFieldName = `Cypress ${recordType} Size ${Date.now()}`;
        const fieldRow = (name) => cy.get(`input[value="${name}"]`).closest("tr");

        const addField = (name, typeId) => {
            cy.get("select#newFieldType").select(typeId);
            if (name) {
                cy.get("input#newFieldName").type(name);
            }
            cy.get('button[name="addField"]').click();
        };

        beforeEach(() => {
            cy.setupAdminSession();
            cy.visit(page);
        });

        after(() => {
            cy.setupAdminSession();
            cy.visit(page);
            [groupFieldName, listFieldName].forEach((name) => {
                fieldRow(name)
                    .find(".js-delete-field")
                    .invoke("attr", "data-field-id")
                    .then((fieldId) => {
                        cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/${recordType}/${fieldId}`, null, 200);
                    });
            });
        });

        it("loads from People Settings", () => {
            cy.visit("/admin/people");
            cy.get(`#memberPortalStatus ~ .row a[href$="${page}"]`).click();
            cy.location("pathname").should("include", page);
            cy.contains(`Custom ${label} Fields Editor`);
        });

        it("refuses a blank name", () => {
            addField("", "1");
            cy.contains("You must enter a name");
        });

        it("shows readable permission labels in the Security Option dropdown", () => {
            const labels = {
                1: "All Users",
                2: "Administrator",
                3: "Add Records",
                4: "Edit Records",
                5: "Delete Records",
                7: "Manage Groups and Roles",
                8: "Manage Donations and Finance",
                9: "Notes",
            };
            Object.entries(labels).forEach(([value, label]) => {
                cy.get(`select[name="newFieldSec"] option[value="${value}"]`).should("have.text", label);
            });
            cy.get('select[name="newFieldSec"]').should("not.contain", "bAll").and("not.contain", "bNotes");
        });

        it("adds a drop-down field with its own option list", () => {
            addField(listFieldName, "12");
            fieldRow(listFieldName)
                .contains("a", "Edit List Options")
                .should("have.attr", "href")
                .and("match", new RegExp(`/admin/system/options\\?mode=${listMode}&ListID=\\d+$`));
        });

        // gh #12615: a Person from Group field with no group does not block saving other fields.
        it("saves other fields while an untouched Person from Group field has no group", () => {
            addField(groupFieldName, "9");
            fieldRow(groupFieldName).find('select[name$="[special]"]').should("have.value", "0");
            fieldRow(groupFieldName).find(".js-needs-group").should("be.visible");

            fieldRow(listFieldName)
                .find('select[name$="[fieldSecurity]"]')
                .then(($select) => {
                    const other = $select
                        .find("option")
                        .toArray()
                        .map((option) => option.value)
                        .find((value) => value !== $select.val());
                    cy.wrap($select).select(other);
                    cy.get('button[name="saveChanges"]').click();
                    cy.contains("Changes not saved!").should("not.exist");
                    cy.visit(page);
                    fieldRow(listFieldName).find('select[name$="[fieldSecurity]"]').should("have.value", other);
                });
            fieldRow(groupFieldName).find('select[name$="[special]"]').should("have.value", "0");
            fieldRow(groupFieldName).find(".js-needs-group").should("be.visible");
        });

        it("still requires a group when the Person from Group field itself is edited", () => {
            fieldRow(groupFieldName)
                .find('select[name$="[fieldSecurity]"]')
                .then(($select) => {
                    const other = $select
                        .find("option")
                        .toArray()
                        .map((option) => option.value)
                        .find((value) => value !== $select.val());
                    cy.wrap($select).select(other);
                });
            cy.get('button[name="saveChanges"]').click();
            cy.contains("Changes not saved!");
            fieldRow(groupFieldName).contains("You must select a group.");

            fieldRow(groupFieldName).find('select[name$="[special]"]').select(1);
            fieldRow(groupFieldName)
                .find('select[name$="[special]"]')
                .invoke("val")
                .then((groupId) => {
                    cy.get('button[name="saveChanges"]').click();
                    cy.contains("Changes not saved!").should("not.exist");
                    cy.visit(page);
                    fieldRow(groupFieldName).find('select[name$="[special]"]').should("have.value", groupId);
                    fieldRow(groupFieldName).find(".js-needs-group").should("not.exist");
                });
        });

        it("keeps the fields table inside its card on a phone", () => {
            cy.viewport(430, 900);
            cy.visit(page);
            checkFieldsTableOnPhone();
        });

        it("rejects a post without a CSRF token", () => {
            cy.request({
                method: "POST",
                url: page,
                form: true,
                body: { addField: "", newFieldName: "Cypress Forged Field", newFieldType: 1 },
                failOnStatusCode: false,
            })
                .its("status")
                .should("eq", 403);
        });
    });

    it("requires a browser session even for an administrator API key", () => {
        [PERSON_EDITOR, FAMILY_EDITOR].forEach((page) => {
            cy.makePrivateAdminAPICall("GET", page, null, 403);
            cy.makePrivateAdminAPICall("POST", page, {}, 403);
        });
    });
});

describe("Custom field editors — administrators only", () => {
    it("turns away a signed-in user who is not an administrator", () => {
        cy.setupStandardSession();
        [PERSON_EDITOR, FAMILY_EDITOR].forEach((page) => {
            cy.visit(page, { failOnStatusCode: false });
            cy.location("pathname").should("not.include", page);
            cy.get("#newFieldName").should("not.exist");
        });
    });
});

// ------------------------------------------------------------------ //
// Delete button CSP regression — gh #8520
// Verifies that the Delete button on custom field rows:
//   1. Uses data-* attributes (not inline onclick) for CSP compliance
//   2. Triggers the bootbox confirmation dialog via event delegation
//   3. Cancel leaves the field intact; Confirm deletes it
// ------------------------------------------------------------------ //

describe("Person Custom Fields — Delete button (CSP regression #8520)", () => {
    const fieldName = "Cypress Person Delete Test";

    before(() => {
        cy.setupAdminSession();
        // Create a test field via UI form so it exists for the tests below
        cy.visit(PERSON_EDITOR);
        cy.get("select#newFieldType").select("1");
        cy.get("input#newFieldName").clear().type(fieldName);
        cy.get('button[name="addField"]').click();
        cy.get(`input[value="${fieldName}"]`).should("exist");
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit(PERSON_EDITOR);
    });

    it("Delete button has data-field-name/data-field-id attrs and no onclick", () => {
        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`).then(
            ($btn) => {
                expect($btn).to.have.attr("data-field-id");
                expect($btn).to.not.have.attr("onclick");
            },
        );
    });

    it("clicking Delete opens bootbox; Cancel leaves field intact", () => {
        // Open the dropdown
        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`)
            .closest(".dropdown")
            .find("[data-bs-toggle='dropdown']")
            .click();

        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`).click();

        cy.get(".bootbox").should("be.visible");
        cy.get(".bootbox .btn-secondary").click({ force: true });

        // Field still present after cancel
        cy.get(`input[value="${fieldName}"]`).should("exist");
    });

    it("confirming Delete removes the field and shows success notification", () => {
        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`)
            .closest(".dropdown")
            .find("[data-bs-toggle='dropdown']")
            .click();

        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`).click();

        cy.get(".bootbox-accept").should("be.visible").click();

        cy.url().should("include", "deleted=1");
        cy.contains("Field deleted successfully").should("be.visible");
        cy.get(`input[value="${fieldName}"]`).should("not.exist");
    });
});

describe("Family Custom Fields — Delete button (CSP regression #8520)", () => {
    const fieldName = "Cypress Family Delete Test";

    before(() => {
        cy.setupAdminSession();
        cy.visit(FAMILY_EDITOR);
        cy.get("select#newFieldType").select("1");
        cy.get("input#newFieldName").clear().type(fieldName);
        cy.get('button[name="addField"]').click();
        cy.get(`input[value="${fieldName}"]`).should("exist");
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit(FAMILY_EDITOR);
    });

    it("Delete button has data-field-name/data-field-id attrs and no onclick", () => {
        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`).then(
            ($btn) => {
                expect($btn).to.have.attr("data-field-id");
                expect($btn).to.not.have.attr("onclick");
            },
        );
    });

    it("clicking Delete opens bootbox; Cancel leaves field intact", () => {
        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`)
            .closest(".dropdown")
            .find("[data-bs-toggle='dropdown']")
            .click();

        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`).click();

        cy.get(".bootbox").should("be.visible");
        cy.get(".bootbox .btn-secondary").click({ force: true });

        cy.get(`input[value="${fieldName}"]`).should("exist");
    });

    it("confirming Delete removes the field and shows success notification", () => {
        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`)
            .closest(".dropdown")
            .find("[data-bs-toggle='dropdown']")
            .click();

        cy.get(`.js-delete-field[data-field-name="${fieldName}"]`).click();

        cy.get(".bootbox-accept").should("be.visible").click();

        cy.url().should("include", "deleted=1");
        cy.contains("Field deleted successfully").should("be.visible");
        cy.get(`input[value="${fieldName}"]`).should("not.exist");
    });
});

[
    { recordType: "person", page: PERSON_EDITOR, fieldName: "Cypress Person Reorder Test" },
    { recordType: "family", page: FAMILY_EDITOR, fieldName: "Cypress Family Reorder Test" },
].forEach(({ recordType, page, fieldName }) => {
    describe(`${recordType} custom fields — Move up / Move down`, () => {
        const fieldRow = () => cy.get(`input[value="${fieldName}"]`).closest("tr");

        const moveField = (direction) => {
            cy.intercept("PUT", `**/admin/api/system/custom-fields/${recordType}/*/order`).as("moveField");
            fieldRow().find("[data-bs-toggle='dropdown']").click();
            fieldRow().find(`.js-reorder-field[data-direction="${direction}"]`).click();
            cy.wait("@moveField").its("response.statusCode").should("eq", 200);
        };

        before(() => {
            cy.setupAdminSession();
            cy.visit(page);
            cy.get("select#newFieldType").select("1");
            cy.get("input#newFieldName").clear().type(fieldName);
            cy.get('button[name="addField"]').click();
            cy.get(`input[value="${fieldName}"]`).should("exist");
        });

        beforeEach(() => {
            cy.setupAdminSession();
            cy.visit(page);
        });

        after(() => {
            cy.setupAdminSession();
            cy.visit(page);
            fieldRow()
                .find(".js-delete-field")
                .invoke("attr", "data-field-id")
                .then((fieldId) => {
                    cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/${recordType}/${fieldId}`, null, 200);
                });
        });

        it("moves the field one row up, then back down", () => {
            fieldRow()
                .invoke("index")
                .then((row) => {
                    moveField("up");
                    fieldRow().invoke("index").should("eq", row - 1);

                    moveField("down");
                    fieldRow().invoke("index").should("eq", row);
                });
        });
    });
});

[
    { recordType: "person", page: PERSON_EDITOR },
    { recordType: "family", page: FAMILY_EDITOR },
].forEach(({ recordType, page }) => {
    describe(`${recordType} custom fields — names are stored as typed`, () => {
        const fieldName = `Cypress ${recordType} Mother's name`;
        const fieldInput = () => cy.get(`input[value="${fieldName}"]`);

        it("keeps an apostrophe through add, save and the duplicate check", () => {
            cy.setupAdminSession();
            cy.visit(page);
            cy.get("select#newFieldType").select("1");
            cy.get("input#newFieldName").type(fieldName);
            cy.get('button[name="addField"]').click();
            fieldInput().should("exist");

            cy.get('button[name="saveChanges"]').click();
            fieldInput().should("exist");

            cy.get("select#newFieldType").select("1");
            cy.get("input#newFieldName").clear().type(fieldName);
            cy.get('button[name="addField"]').click();
            fieldInput().should("have.length", 1);

            fieldInput()
                .closest("tr")
                .find(".js-delete-field")
                .should("have.attr", "data-field-name", fieldName)
                .invoke("attr", "data-field-id")
                .then((fieldId) => {
                    cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/${recordType}/${fieldId}`, null, 200);
                });
        });
    });
});
