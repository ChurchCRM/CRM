const CONFIG = "src/Include/Config.php";
const BACKUP = "temp/outage-Config.php";
const restore = () => cy.shell(`if [ -f ${BACKUP} ]; then cat ${BACKUP} > ${CONFIG} && rm ${BACKUP}; fi`);

describe("Database server outage", () => {
    before(restore);
    afterEach(() => {
        restore();
        // PHP rechecks Config.php every two seconds; later specs must not see the broken copy.
        cy.wait(3000);
    });

    it("answers 503, keeps retrying, and comes back on its own", () => {
        // Port 1 is closed, so the connection fails the way it does while a database server restarts.
        cy.shell(`mkdir -p temp && cp ${CONFIG} ${BACKUP} && sed -e "s/^\\$sSERVERNAME = .*/\\$sSERVERNAME = '127.0.0.1';/" -e "s/^\\$dbPort = .*/\\$dbPort = '1';/" ${BACKUP} > ${CONFIG}`);
        cy.wait(3000);

        cy.request({ url: "/session/begin", failOnStatusCode: false }).then((response) => {
            expect(response.status).to.eq(503);
            expect(response.headers["retry-after"]).to.eq("30");
        });
        cy.visit("/session/begin", { failOnStatusCode: false });
        cy.contains("The database server is not answering").should("be.visible");
        cy.get('meta[http-equiv="refresh"]').should("have.attr", "content", "30");

        restore();
        cy.get("input[name=User]", { timeout: 45000 }).should("be.visible");
    });
});
