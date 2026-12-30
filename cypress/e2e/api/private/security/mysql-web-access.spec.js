import { absoluteUrl } from "../../../../support/urls";

const paths = [
    "/mysql",
    "/mysql/",
    "/mysql/install/Install.sql",
    "/mysql/upgrade/6.3.0.sql",
    "/mysql/upgrade/6.6.0.php",
];

function expectMysqlAccessDenied() {
    for (const path of paths) {
        cy.request({ url: absoluteUrl(path), failOnStatusCode: false, followRedirect: false }).then(({ status }) => {
            expect(status, path).to.equal(403);
        });
    }
}

describe("MySQL install and upgrade files", () => {
    it("refuses direct requests from a signed-out visitor", () => {
        expectMysqlAccessDenied();
    });

    it("refuses direct requests from a signed-in administrator", () => {
        cy.setupAdminApiSession();
        expectMysqlAccessDenied();
    });
});
