// Staff set a family's envelope number, home phone and family custom fields in the
// family editor. Specs post its form the way the page does.

/**
 * Signs in as the administrator and saves the family editor for `familyId` with every
 * field as the form shows it, changed by `changes` (form field name => value; custom
 * fields are named by their column, e.g. c5). Yields the response: a 302 to the family
 * page when it saved.
 */
export const saveFamilyEditor = (familyId, changes) =>
    cy.readEnv("admin.username").then((username) =>
        cy.readEnv("admin.password").then((password) => {
            cy.clearCookies();
            cy.request({ method: "POST", url: "/session/begin", form: true, followRedirect: false, body: { User: username, Password: password } })
                .its("status")
                .should("eq", 302);
            const url = `/FamilyEditor.php?FamilyID=${familyId}`;
            return cy.request(url).then((page) => {
                const form = Cypress.$(new DOMParser().parseFromString(page.body, "text/html")).find("#familyEditor");
                expect(form.length, "family editor form").to.eq(1);
                const body = {};
                form.serializeArray().forEach(({ name, value }) => {
                    body[name] = value;
                });
                Object.entries(changes).forEach(([name, value]) => {
                    body[name] = String(value);
                });
                body.FamilySubmit = "";
                return cy.request({ method: "POST", url, form: true, body, followRedirect: false });
            });
        }),
    ).then((response) => {
        expect(response.status, "family editor saved").to.eq(302);
        expect(String(response.headers.location)).to.match(new RegExp(`/people/family/${familyId}$`));
        return response;
    });
