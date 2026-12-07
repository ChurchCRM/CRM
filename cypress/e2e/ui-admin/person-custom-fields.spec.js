/// <reference types="cypress" />

const PERSON_EDITOR = "/admin/people/custom-fields";

describe("Person Custom Fields", () => {
    const groupFieldName = `Cypress Mentor ${Date.now()}`;
    const listFieldName = `Cypress Shirt Size ${Date.now()}`;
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
        cy.visit(PERSON_EDITOR);
    });

    after(() => {
        cy.setupAdminSession();
        cy.visit(PERSON_EDITOR);
        [groupFieldName, listFieldName].forEach((name) => {
            fieldRow(name)
                .find(".js-delete-field")
                .invoke("attr", "data-field-id")
                .then((fieldId) => {
                    cy.makePrivateAdminAPICall("DELETE", `/admin/api/system/custom-fields/person/${fieldId}`, null, 200);
                });
        });
    });

    it("shows readable permission labels in the Security Option dropdown", () => {
        cy.get('select[name="newFieldSec"] option[value="1"]').should("have.text", "All Users");
        cy.get('select[name="newFieldSec"] option[value="2"]').should("have.text", "Administrator");
        cy.get('select[name="newFieldSec"] option[value="9"]').should("have.text", "Notes");
        cy.get('select[name="newFieldSec"]').should("not.contain", "bAll").and("not.contain", "bNotes");
    });

    it("loads from People Settings", () => {
        cy.visit("/admin/people");
        cy.get('#memberPortalStatus ~ .row a[href$="/admin/people/custom-fields"]').click();
        cy.location("pathname").should("match", /\/admin\/people\/custom-fields$/);
        cy.contains("Custom Person Fields Editor");
    });

    it("refuses a blank name", () => {
        addField("", "1");
        cy.contains("You must enter a name");
    });

    it("adds a drop-down field with its own option list", () => {
        addField(listFieldName, "12");
        fieldRow(listFieldName)
            .contains("a", "Edit List Options")
            .should("have.attr", "href")
            .and("match", /\/admin\/system\/options\?mode=custom&ListID=\d+$/);
    });

    it("saves nothing until a Person from Group field has a group", () => {
        addField(groupFieldName, "9");
        fieldRow(groupFieldName).find('select[name$="[special]"]').should("have.value", "0");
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
                cy.visit(PERSON_EDITOR);
                fieldRow(groupFieldName).find('select[name$="[special]"]').should("have.value", groupId);
            });
    });

    it("rejects a post without a CSRF token", () => {
        cy.request({
            method: "POST",
            url: PERSON_EDITOR,
            form: true,
            body: { addField: "", newFieldName: "Cypress Forged Field", newFieldType: 1 },
            failOnStatusCode: false,
        })
            .its("status")
            .should("eq", 403);
    });

    it("requires a browser session even for an administrator API key", () => {
        cy.makePrivateAdminAPICall("GET", PERSON_EDITOR, null, 403);
        cy.makePrivateAdminAPICall("POST", PERSON_EDITOR, {}, 403);
    });
});

describe("Family Custom Fields", () => {
    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("should load Custom Family Fields Editor without errors", () => {
        cy.visit("FamilyCustomFieldsEditor.php");
        cy.contains("Custom Family Fields Editor").should("exist");
        cy.get("body").should("not.contain", "Fatal error");
        cy.get("body").should("not.contain", "TypeError");
        cy.get("body").should("not.contain", "BadMethodCallException");
    });

    it("shows readable permission labels in the Security Option dropdown", () => {
        cy.visit("FamilyCustomFieldsEditor.php");
        cy.get('select[name="newFieldSec"] option[value="1"]').should("have.text", "All Users");
        cy.get('select[name="newFieldSec"] option[value="2"]').should("have.text", "Administrator");
        cy.get('select[name="newFieldSec"] option[value="9"]').should("have.text", "Notes");
        cy.get('select[name="newFieldSec"]').should("not.contain", "bAll").and("not.contain", "bNotes");
    });

    it("should save existing family custom fields without crashing", () => {
        cy.visit("FamilyCustomFieldsEditor.php");

        // Only test save if fields exist (Save Changes button is present)
        cy.get("body").then(($body) => {
            if ($body.find('button[name="SaveChanges"]').length > 0) {
                cy.get('button[name="SaveChanges"]').click();
                // After save, page reloads — verify no fatal errors
                cy.get("body").should("not.contain", "Fatal error");
                cy.get("body").should("not.contain", "BadMethodCallException");
                cy.contains("Custom Family Fields Editor").should("exist");
            }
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
        cy.visit("FamilyCustomFieldsEditor.php");
        cy.get("select#newFieldType").select("1");
        cy.get("input#newFieldName").clear().type(fieldName);
        cy.get('button[name="AddField"]').click();
        cy.get(`input[value="${fieldName}"]`).should("exist");
    });

    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit("FamilyCustomFieldsEditor.php");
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
    { recordType: "person", page: PERSON_EDITOR, addButton: "addField", saveButton: "saveChanges", fieldName: "Cypress Person Reorder Test" },
    { recordType: "family", page: "/FamilyCustomFieldsEditor.php", addButton: "AddField", saveButton: "SaveChanges", fieldName: "Cypress Family Reorder Test" },
].forEach(({ recordType, page, addButton, fieldName }) => {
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
            cy.get(`button[name="${addButton}"]`).click();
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
    { recordType: "person", page: PERSON_EDITOR, addButton: "addField", saveButton: "saveChanges" },
    { recordType: "family", page: "/FamilyCustomFieldsEditor.php", addButton: "AddField", saveButton: "SaveChanges" },
].forEach(({ recordType, page, addButton, saveButton }) => {
    describe(`${recordType} custom fields — names are stored as typed`, () => {
        const fieldName = `Cypress ${recordType} Mother's name`;
        const fieldInput = () => cy.get(`input[value="${fieldName}"]`);

        it("keeps an apostrophe through add, save and the duplicate check", () => {
            cy.setupAdminSession();
            cy.visit(page);
            cy.get("select#newFieldType").select("1");
            cy.get("input#newFieldName").type(fieldName);
            cy.get(`button[name="${addButton}"]`).click();
            fieldInput().should("exist");

            cy.get(`button[name="${saveButton}"]`).click();
            fieldInput().should("exist");

            cy.get("select#newFieldType").select("1");
            cy.get("input#newFieldName").clear().type(fieldName);
            cy.get(`button[name="${addButton}"]`).click();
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
