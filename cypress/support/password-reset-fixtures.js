const FILE = "cypress/support/password-reset-fixtures.js";

function query(sql, params = []) {
    return cy.task("db:query", { sql, params, fixture: FILE }).then((result) => {
        expect(result.error).to.equal(null);
        return result.rows;
    });
}

export function resetUserFixture() {
    return query("SELECT * FROM user_usr WHERE usr_UserName = ?", ["tony.wade@example.com"]).then((rows) => {
        expect(rows).to.have.length(1);
        return rows[0];
    });
}

export function resetUserState(user) {
    return query("SELECT * FROM user_usr WHERE usr_per_ID = ?", [user.usr_per_ID]);
}

export function resetTokenState(key) {
    return query("SELECT * FROM tokens WHERE token = ?", [key]);
}

export function seedResetToken(key, userId, type = "password", expired = false, remaining = 1) {
    return query("INSERT INTO tokens (token, type, reference_id, valid_until_date, remainingUses) VALUES (?, ?, ?, ?, ?)",
        [key, type, userId, expired ? "2000-01-01 00:00:00" : "2099-01-01 00:00:00", remaining]);
}

export function blockedResetUser(column) {
    expect(["per_DateDeceased", "per_DateDeactivated"]).to.include(column);
    return query(`SELECT usr_per_ID FROM user_usr JOIN person_per ON per_ID = usr_per_ID WHERE ${column} IS NOT NULL LIMIT 1`).then((rows) => {
        expect(rows).to.have.length(1);
        return rows[0].usr_per_ID;
    });
}

export function cleanupResetFixture(key, user) {
    query("DELETE FROM tokens WHERE token = ?", [key]);
    const columns = ["usr_Password", "usr_apiKey", "usr_NeedPasswordChange", "usr_LastLogin", "usr_LoginCount", "usr_FailedLogins"];
    return query(`UPDATE user_usr SET ${columns.map((column) => `${column} = ?`).join(", ")} WHERE usr_per_ID = ?`,
        [...columns.map((column) => user[column]), user.usr_per_ID]);
}

export function resetCsrfFixture(user) {
    const key = crypto.randomUUID().replaceAll("-", "") + crypto.randomUUID().replaceAll("-", "");
    return seedResetToken(key, user.usr_per_ID)
        .then(() => cy.request(`/session/forgot-password/set/${key}`))
        .then(({ body }) => {
            const match = body.match(/name="csrf_token" value="([^"]+)"/);
            expect(match, "recovery form CSRF token").not.to.equal(null);
            return query("DELETE FROM tokens WHERE token = ?", [key]).then(() => match[1]);
        });
}

export function personEmail(personId) {
    return query("SELECT per_Email FROM person_per WHERE per_ID = ?", [personId]).then((rows) => rows[0].per_Email);
}

export function setUserName(personId, userName) {
    return query("UPDATE user_usr SET usr_UserName = ? WHERE usr_per_ID = ?", [userName, personId]);
}

export function setPersonEmail(personId, email) {
    return query("UPDATE person_per SET per_Email = ? WHERE per_ID = ?", [email, personId]);
}

export function otherUserId(personId) {
    // The other account must have a person row with a real email address
    // (its email is read next and used as the recovery identifier), and that
    // email must not be any account's username: usr_UserName is unique, and
    // a spec later renames the fixture account to this email, which the
    // database refuses when another account already uses it as a username.
    // Several seeded accounts use their own email as their username, so an
    // unordered pick lands on one of them and the rename fails with a
    // duplicate-key error. A NULL email fails the premise the other way:
    // it passes the NOT EXISTS check (a comparison with NULL is never
    // true), the rename sets the fixture username to NULL, and the reset
    // request goes out with no identifier at all.
    return query(
        "SELECT usr_per_ID FROM user_usr JOIN person_per ON per_ID = usr_per_ID WHERE usr_per_ID <> ? AND person_per.per_Email IS NOT NULL AND TRIM(person_per.per_Email) <> '' AND NOT EXISTS (SELECT 1 FROM user_usr AS taken WHERE taken.usr_UserName = person_per.per_Email) ORDER BY usr_per_ID LIMIT 1",
        [personId],
    ).then((rows) => rows[0].usr_per_ID);
}
