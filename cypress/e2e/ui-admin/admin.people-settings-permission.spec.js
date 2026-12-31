/// <reference types="cypress" />

import { editorAccess, finishRolesUpgrade, restoreRolesUpgrade, saveEditorRoles } from "../../support/user-access";

// noperm.user (901) gets a custom role that grants only people.settings.manage (#14933).
const STAFF = "zero-permission-staff";
const STAFF_ID = 901;
const ROLE = "Cy people settings role";
let roleKey;
const PREFIX = "CyPS";
const SETTING = "/admin/api/system/config/sDirectoryDisclaimer2";
const MODE = "/admin/api/system/config/sAuthorizationMode";

const api = (method, url, body = null, expected = 200) => cy.personaAPICall(STAFF, method, url, body, expected);
const admin = (method, url, body = null, expected = 200) => cy.personaAPICall("core-administrator", method, url, body, expected);
const doc = (body) => Cypress.$(new DOMParser().parseFromString(body, "text/html"));
const page = (url) => cy.request({ url, followRedirect: false });
const postForm = (url, fields) =>
    cy.request({
        method: "POST",
        url,
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body: new URLSearchParams(fields).toString(),
        followRedirect: false,
    });

const submitRoleForm = (url, action, fields) =>
    cy.request(url).then(({ body }) => {
        const token = doc(body).find("#roleEditorForm input[name=csrf_token]").val();
        postForm(action, [["csrf_token", token], ...fields])
            .its("status")
            .should("eq", 302);
    });

const roleKeys = () => {
    cy.setupAdminSession({ forceLogin: true });
    return cy.request("/admin/system/roles").then(({ body }) =>
        doc(body)
            .find('[data-cy="role"]')
            .filter((_, card) => card.textContent.includes(ROLE))
            .map((_, card) => card.dataset.role)
            .get(),
    );
};

const removeRole = () => {
    saveEditorRoles(STAFF_ID, []);
    roleKeys().then((keys) => {
        for (const key of keys) {
            submitRoleForm("/admin/system/roles/" + key + "/edit", "/admin/system/roles/" + key + "/delete", []);
        }
    });
};

const allowedPages = [
    "/admin/people",
    "/admin/system/options?mode=famroles",
    "/admin/system/options?mode=classes",
    "/people/properties/p",
    "/people/properties/f",
    "/admin/people/custom-fields",
    "/admin/people/family-custom-fields",
    "/admin/people/important-dates",
];

const deniedPage = (url) =>
    cy.request({ url, followRedirect: false, failOnStatusCode: false }).then((response) => {
        if (response.status === 302) {
            expect(response.headers.location, url).to.contain("/v2/access-denied");
        } else {
            expect(response.status, url).to.eq(403);
        }
    });

const propertyId = (body, name) =>
    doc(body)
        .find(".delete-property-btn")
        .filter((_, button) => button.dataset.propertyName === name)
        .attr("data-property-id");

const customFields = [
    { page: "/admin/people/custom-fields", original: null },
    { page: "/admin/people/family-custom-fields", original: null },
];

const saveCustomField = (field, name) =>
    cy.request(field.page).then(({ body }) => {
        const parsed = doc(body);
        const security = parsed.find('[name="fields[c2][fieldSecurity]"]').val();
        return postForm(field.page, [
            ["csrf_token", parsed.find('form[data-custom-field-type] input[name="csrf_token"]').val()],
            ["saveChanges", ""],
            ["fields[c2][name]", name],
            ["fields[c2][fieldSecurity]", security],
        ])
            .its("status")
            .should("eq", 302);
    });

describe("A user with only the People settings permission", () => {
    let originalSetting;
    let legacy;
    let marker;

    before(() => {
        removeRole();
        submitRoleForm("/admin/system/roles/new", "/admin/system/roles/new", [
            ["name", ROLE],
            ["roles[]", "people.settings"],
        ]);
        roleKeys().then(([key]) => {
            roleKey = key;
            saveEditorRoles(STAFF_ID, [key]);
        });
        editorAccess(STAFF_ID).then((access) => {
            expect(access.roles).to.deep.eq([roleKey]);
            expect(access.legacy).to.deep.eq([]);
        });
        admin("GET", SETTING).then(({ body }) => {
            originalSetting = body.value ?? "";
        });
    });

    beforeEach(() => {
        marker = PREFIX + Date.now();
        legacy = undefined;
    });

    afterEach(() => {
        cy.then(() => {
            if (legacy) {
                restoreRolesUpgrade(legacy);
                legacy = undefined;
            }
            cy.setupPersonaSession("core-administrator", { forceLogin: true });
            for (const field of customFields) {
                if (field.original !== null) {
                    saveCustomField(field, field.original);
                    field.original = null;
                }
            }
            admin("POST", SETTING, { value: originalSetting });
            for (const list of [1, 2]) {
                admin("GET", "/admin/api/options/" + list).then(({ body }) => {
                    for (const option of body.filter((o) => o.optionName.startsWith(PREFIX))) {
                        admin("DELETE", "/admin/api/options/" + list + "/" + option.optionId);
                    }
                });
            }
            admin("GET", "/admin/api/important-date-types").then(({ body }) => {
                for (const type of body.types.filter((t) => t.name.startsWith(PREFIX))) {
                    admin("DELETE", "/admin/api/important-date-types/" + type.id);
                }
            });
            for (const cls of ["p", "f"]) {
                cy.request("/people/properties/" + cls).then(({ body }) => {
                    doc(body)
                        .find(".delete-property-btn")
                        .filter((_, button) => button.dataset.propertyName.startsWith(PREFIX))
                        .each((_, button) => {
                            admin("DELETE", "/admin/api/properties/definition/" + button.dataset.propertyId);
                        });
                });
            }
        });
    });

    after(removeRole);

    for (const mode of ["both", "roles-only"]) {
        it("opens and saves every People settings page and is refused administrator-only operations in " + mode + " mode", () => {
            if (mode === "roles-only") {
                finishRolesUpgrade().then((state) => {
                    legacy = state;
                });
                admin("POST", MODE, { value: "roles-only" });
            }
            admin("GET", MODE).its("body.value").should("eq", mode);

            cy.setupPersonaSession(STAFF, { forceLogin: true });
            for (const url of allowedPages) {
                page(url).then(({ status }) => expect(status, url).to.eq(200));
            }

            page("/admin/people").then(({ body }) => {
                const parsed = doc(body);
                expect(parsed.find("#peopleNewMembers").length).to.eq(1);
                expect(parsed.find("#peopleGrades").length).to.eq(0);
                expect(parsed.find("#memberPortalStatus").length).to.eq(0);
                expect(parsed.find('a[href$="/admin/system/options?mode=grades"]').length).to.eq(0);
            });
            for (const url of allowedPages.slice(1, -1)) {
                page(url).then(({ body }) => {
                    expect(doc(body).find('.btn-list a[href$="/admin/people"]').length, url + " People Settings link").to.be.greaterThan(0);
                });
            }
            page("/people/important-dates").then(({ body }) => {
                expect(doc(body).find('.btn-list a[href$="/admin/people/important-dates"]').length).to.be.greaterThan(0);
            });

            // People Settings itself, and the read-only church address it copies.
            api("POST", SETTING, { value: marker });
            api("GET", SETTING).its("body.value").should("eq", marker);
            page("/admin/people").its("body").should("contain", marker);
            for (const key of ["sChurchCountry", "sChurchState", "sChurchCity", "sChurchZip"]) {
                api("GET", "/admin/api/system/config/" + key);
                admin("GET", "/admin/api/system/config/" + key).then(({ body }) => {
                    api("POST", "/admin/api/system/config/" + key, { value: body.value ?? "" }, 403);
                });
            }

            // Family roles and classifications.
            for (const [list, url] of [
                [2, "/admin/system/options?mode=famroles"],
                [1, "/admin/system/options?mode=classes"],
            ]) {
                const renamed = marker + "List" + list + "Renamed";
                api("POST", "/admin/api/options/" + list, { name: marker + "List" + list }).then(({ body }) => {
                    api("PATCH", "/admin/api/options/" + list + "/" + body.optionId, { name: renamed });
                });
                page(url).then(({ body }) => {
                    const names = doc(body)
                        .find("#optionsTable .option-name-input")
                        .map((_, input) => input.value)
                        .get();
                    expect(names, url).to.include(renamed);
                });
            }

            // Person and family properties.
            for (const [cls, type] of [
                ["p", 1],
                ["f", 2],
            ]) {
                const name = marker + "Property" + cls;
                const url = "/people/properties/" + cls;
                api("POST", "/admin/api/properties/definitions", { class: cls, propertyTypeId: type, names: name })
                    .its("body.created")
                    .should("eq", 1);
                page(url).then(({ body }) => {
                    const id = propertyId(body, name);
                    expect(id, name).to.be.a("string");
                    const button = doc(body).find('.delete-property-btn[data-property-id="' + id + '"]');
                    postForm("/people/properties/" + id + "/status", [
                        ["csrf_token", button.attr("data-csrf-token")],
                        ["active", "0"],
                    ])
                        .its("status")
                        .should("eq", 303);
                    page(url).then((afterSave) => {
                        const row = doc(afterSave)
                            .find('.delete-property-btn[data-property-id="' + id + '"]')
                            .closest("tr");
                        expect(row.text()).to.contain("Inactive");
                    });
                });
            }

            // Person and family custom fields.
            for (const field of customFields) {
                page(field.page).then(({ body }) => {
                    field.original = String(doc(body).find('input[name="fields[c2][name]"]').val());
                    saveCustomField(field, marker);
                    page(field.page).then((afterSave) => {
                        expect(doc(afterSave).find('input[name="fields[c2][name]"]').val(), field.page).to.eq(marker);
                    });
                });
            }

            // Important date types.
            api("POST", "/admin/api/important-date-types", { name: marker + "Date", appliesTo: "person" }, 201).then(({ body }) => {
                const type = body.types.find((t) => t.name === marker + "Date");
                expect(type, "new important date type").to.exist;
                api("PATCH", "/admin/api/important-date-types/" + type.id, { name: marker + "DateRenamed" });
            });
            api("GET", "/admin/api/important-date-types").then(({ body }) => {
                expect(body.types.map((t) => t.name)).to.include(marker + "DateRenamed");
            });

            // Retained administrator-only operations.
            for (const url of [
                "/admin/system/options?mode=grades",
                "/admin/system/options?mode=grptypes",
                "/people/properties/g",
                "/people/properties/types",
                "/admin/properties/11/edit",
                "/admin/system/users",
            ]) {
                deniedPage(url);
            }
            const forbiddenConfig = [
                ["iGradePromotionMonth", "2"],
                ["bMemberSignIn", "1"],
                ["sAuthorizationMode", "both"],
            ];
            for (const [key, value] of forbiddenConfig) {
                api("POST", "/admin/api/system/config/" + key, { value }, 403);
            }
            api("POST", "/admin/api/grades/promotion", {}, 403);
            api("POST", "/admin/api/member-portal/sign-in", {}, 403);
            api("POST", "/admin/api/options/6", { name: marker + "Grade" }, 403);
            api("POST", "/admin/api/options/3", { name: marker + "GroupType" }, 403);
            api("POST", "/admin/api/properties/definitions", { class: "g", propertyTypeId: 3, names: marker + "Group" }, 403);
            api("DELETE", "/admin/api/properties/definition/11", null, 403);
            admin("GET", MODE).its("body.value").should("eq", mode);
        });
    }
});
