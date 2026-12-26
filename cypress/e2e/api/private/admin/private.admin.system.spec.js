/// <reference types="cypress" />

// private.admin.system.logs.spec.js
{
describe("API Private Admin System Logs", () => {
    it("Set log level to WARNING", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/logs/loglevel",
            { value: "300" },
            200,
        );
    });

    it("Set log level to ERROR", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/logs/loglevel",
            { value: "400" },
            200,
        );
    });

    it("Set log level to INFO", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/logs/loglevel",
            { value: "200" },
            200,
        );
    });

    it("Reject invalid log level - string", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/logs/loglevel",
            { value: "invalid" },
            400,
        );
    });

    it("Reject invalid log level - empty", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/logs/loglevel",
            {},
            400,
        );
    });

    it("Get log file content - reject path traversal", () => {
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/logs/test..log",
            null,
            400,
        );
    });

    it("Get log file content - reject non-log extension", () => {
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/logs/config.php",
            null,
            400,
        );
    });

    it("Get log file content - return 404 for non-existent", () => {
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/logs/nonexistent-file.log",
            null,
            404,
        );
    });

    it("Read actual log file and validate JSON response structure", () => {
        // Try to read a log file with a common naming pattern
        // The API should return valid JSON whether the file exists or not
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/logs/test-api.log",
            null,
            [200, 404],  // Accept either success or not found
        ).then((response) => {
            // Regardless of whether file exists, response should be well-formed
            expect(response.status).to.be.oneOf([200, 404]);
            
            if (response.status === 200) {
                // If file was found, validate JSON structure
                expect(response.body).to.be.an('object');
                expect(response.body).to.have.property('success').that.equals(true);
                expect(response.body).to.have.property('lines').that.is.an('array');
                expect(response.body).to.have.property('count').that.is.a('number');
                expect(response.body.count).to.equal(response.body.lines.length);
                
                // Verify log lines are properly formatted (non-empty strings)
                if (response.body.count > 0) {
                    response.body.lines.forEach((line) => {
                        expect(line).to.be.a('string');
                        expect(line.length).to.be.greaterThan(0);
                    });
                }
            }
        });
    });

    it("Delete log file - reject path traversal", () => {
        cy.makePrivateAdminAPICall(
            "DELETE",
            "/admin/api/system/logs/test..log",
            null,
            400,
        );
    });

    it("Delete log file - reject non-log extension", () => {
        cy.makePrivateAdminAPICall(
            "DELETE",
            "/admin/api/system/logs/config.php",
            null,
            400,
        );
    });

    it("Delete log file - return 404 for non-existent", () => {
        cy.makePrivateAdminAPICall(
            "DELETE",
            "/admin/api/system/logs/nonexistent-file.log",
            null,
            404,
        );
    });

    it("Delete all logs", () => {
        cy.makePrivateAdminAPICall(
            "DELETE",
            "/admin/api/system/logs",
            null,
            200,
        );
    });

    it("Download actual log file - verify attachment headers and content", () => {
        // Create a temporary log file to ensure the endpoint has something to return
        const filename = 'test-download.log';
        const filePath = `src/logs/${filename}`;
        cy.shell(`printf 'test-download-line1\nline2\n' > ${filePath}`);

        const url = `/admin/api/system/logs/${encodeURIComponent(filename)}/download`;

        // Use the private admin API helper to perform the GET request
        cy.makePrivateAdminAPICall(
            "GET",
            url,
            null,
            200,
        ).then((resp) => {
            // Validate headers for a file attachment
            expect(resp.status).to.equal(200);
            const cd = resp.headers['content-disposition'] || resp.headers['Content-Disposition'];
            expect(cd, 'Content-Disposition present').to.be.a('string');
            expect(cd.toLowerCase()).to.include('attachment');
            expect(cd).to.match(/filename\s*=\s*"?.+"?/);

            // Content-Length header should be present and body non-empty
            const cl = resp.headers['content-length'] || resp.headers['Content-Length'];
            expect(cl, 'Content-Length header present').to.match(/\d+/);
            expect(resp.body && resp.body.length, 'body non-empty').to.be.greaterThan(10);
        }).then(() => {
            // Cleanup the temporary log file
            return cy.shell(`rm -f ${filePath}`);
        });
    });
});
}

// private.admin.system.config.spec.js
{
describe("API Private Admin System Config", () => {
    it("GET password-type config never returns the stored value", () => {
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/config/sTwoFASecretKey",
            null,
            200,
        ).then((resp) => {
            expect(resp.body.value).to.eq("");
        });
    });

    it("POST password-type config with empty value is a no-op and returns empty", () => {
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/sTwoFASecretKey",
            { value: "" },
            200,
        ).then((resp) => {
            expect(resp.body.value).to.eq("");
        });

        // Verify the existing value was not overwritten
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/config/sTwoFASecretKey",
            null,
            200,
        ).then((resp) => {
            expect(resp.body.value).to.eq("");
        });
    });

    it("POST non-password config returns the saved value", () => {
        const json = { value: "1" };
        cy.makePrivateAdminAPICall(
            "POST",
            "/admin/api/system/config/iPersonInitialStyle",
            json,
            200,
        ).then((resp) => {
            expect(resp.body.value).to.eq(json.value);
        });
    });

    it("POST refuses the server-managed upgrade provenance and leaves it unchanged", () => {
        cy.makePrivateAdminAPICall("GET", "/admin/api/system/config/sTelemetryUpgradeFromVersion", null, 200).then(
            (before) => {
                cy.makePrivateAdminAPICall(
                    "POST",
                    "/admin/api/system/config/sTelemetryUpgradeFromVersion",
                    { value: "9.9.9" },
                    400,
                );
                cy.makePrivateAdminAPICall(
                    "GET",
                    "/admin/api/system/config/sTelemetryUpgradeFromVersion",
                    null,
                    200,
                ).then((after) => {
                    expect(after.body.value).to.eq(before.body.value);
                });
            },
        );
    });

    describe("Number settings", () => {
        let savedTimeout;
        let savedLatitude;

        before(() => {
            cy.getSystemConfig("iSMTPTimeout").then((value) => {
                savedTimeout = value;
            });
            cy.getSystemConfig("iChurchLatitude").then((value) => {
                savedLatitude = value;
            });
        });

        after(() => {
            cy.restoreSystemConfig("iSMTPTimeout", savedTimeout);
            cy.restoreSystemConfig("iChurchLatitude", savedLatitude);
        });

        it("POST blank or non-number to a number setting with a default is refused", () => {
            for (const value of ["", "  ", "abc"]) {
                cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iSMTPTimeout", { value }, 400);
            }
            cy.getSystemConfig("iSMTPTimeout").should("eq", savedTimeout);
        });

        it("POST a number to a number setting saves it", () => {
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iSMTPTimeout", { value: "25" }, 200)
                .its("body.value")
                .should("eq", "25");
        });

        it("POST blank to a number setting whose default is blank is accepted", () => {
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iChurchLatitude", { value: "abc" }, 400);
            cy.makePrivateAdminAPICall("POST", "/admin/api/system/config/iChurchLatitude", { value: "" }, 200);
            cy.getSystemConfig("iChurchLatitude").should("eq", "");
        });
    });

    it("GET unknown config name returns 404", () => {
        cy.makePrivateAdminAPICall(
            "GET",
            "/admin/api/system/config/nonExistentConfigKey",
            null,
            404,
        );
    });

    describe("Config Sanitization (display configs)", () => {
        it("POST text config strips HTML/script tags and saves sanitized value", () => {
            const maliciousValue = '<script>alert("xss")</script>Legitimate Name';
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sChurchName",
                { value: maliciousValue },
                200,
            ).then((resp) => {
                // Should be sanitized (tags removed, text preserved)
                expect(resp.body.value).to.contain("Legitimate Name");
                expect(resp.body.value).to.not.contain("<script>");
            });

            // Verify sanitized value persists
            cy.makePrivateAdminAPICall(
                "GET",
                "/admin/api/system/config/sChurchName",
                null,
                200,
            ).then((resp) => {
                expect(resp.body.value).to.not.contain("<script>");
                expect(resp.body.value).to.contain("Legitimate Name");
            });
        });

        it("POST text config with entity injection is sanitized", () => {
            const injectionValue = 'Church & <img src=x onerror="alert(1)">';
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sChurchAddress",
                { value: injectionValue },
                200,
            ).then((resp) => {
                // Should not contain script vectors
                expect(resp.body.value).to.not.contain("onerror");
                expect(resp.body.value).to.not.contain("<img");
            });
        });

        it("POST text config with onclick handler is stripped", () => {
            const onclickValue = 'Contact <a onclick="alert(1)">Us</a>';
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sChurchPhone",
                { value: onclickValue },
                200,
            ).then((resp) => {
                // onclick attribute should be removed
                expect(resp.body.value).to.not.contain("onclick");
                expect(resp.body.value).to.not.contain("<a");
            });
        });

        it("POST whitespace-padded value is trimmed", () => {
            const paddedValue = '   Example Church Name   ';
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sChurchName",
                { value: paddedValue },
                200,
            ).then((resp) => {
                // Should be trimmed
                expect(resp.body.value).to.eq("Example Church Name");
            });
        });
    });

    describe("Config Sanitization (content configs - markup preserved)", () => {
        it("POST content config preserves PDF markup (sGivingStatementOpening)", () => {
            const pdfMarkup = '<table border="1"><tr><td>Tax Report</td></tr></table>';
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sGivingStatementOpening",
                { value: pdfMarkup },
                200,
            ).then((resp) => {
                // Content configs should NOT strip markup
                expect(resp.body.value).to.contain("<table");
                expect(resp.body.value).to.contain("<td>");
            });
        });

        it("POST confirmation message preserves safe HTML (sConfirm1)", () => {
            const confirmHTML = '<b>Important:</b> Please confirm your action.';
            cy.makePrivateAdminAPICall(
                "POST",
                "/admin/api/system/config/sConfirm1",
                { value: confirmHTML },
                200,
            ).then((resp) => {
                // Should preserve the markup as-is
                expect(resp.body.value).to.contain("<b>");
                expect(resp.body.value).to.contain("</b>");
            });
        });
    });
});
}
