const { createHash } = require("node:crypto");
const { readFileSync, writeFileSync } = require("node:fs");
const path = require("node:path");

const demo = path.join(__dirname, "../../src/admin/demo");
const readData = (file) => JSON.parse(readFileSync(path.join(demo, file), "utf8"));
const { families, individuals } = readData("people.json");
const groups = readData("groups.json");
// The pack's own giving plan: the in-app demo generates its giving in DemoGivingService.
const { giving_families: givingFamilies } = JSON.parse(
    readFileSync(path.join(__dirname, "demo-import-pack-giving.json"), "utf8"),
);

const seed = "churchcrm-kansas-city-v1";
const years = { prev: 2024, curr: 2025 };
const memberships = new Map();
const donors = new Map();
const people = [];
const personIds = new Set();
const payments = [];
const pledges = [];

// Ages are measured on fixed dates so repeated runs produce identical files.
const ageDate = [years.curr, 12, 31];
const schoolYearStart = [years.curr, 9, 1];
const genders = [undefined, "male", "female"];
const ageOn = ({ birthYear, birthMonth, birthDay }, [year, month, day]) => {
    if (!birthYear) {
        return null;
    }
    const age = year - birthYear - (month < birthMonth || (month === birthMonth && day < birthDay) ? 1 : 0);
    return age >= 0 ? age : null;
};
const sortKey = (...parts) => createHash("sha256").update(JSON.stringify([seed, ...parts])).digest("hex");
const everyone = [...families.flatMap((family) => family.members), ...individuals];

// Same roster rules as DemoDataService::buildDemoGroupRosters(): preferred people first, then
// others who match, up to the limit. The other picks can differ from the in-app demo.
for (const group of groups) {
    const members = new Set();
    for (const [role, rule] of Object.entries(group.rosters)) {
        const [min, max] = rule.schoolAge ?? rule.age;
        const preferred = new Set(rule.preferred ?? []);
        const rank = (person) => (preferred.has(person.externalId) || preferred.has(person.email) ? "0" : "1")
            + sortKey(group.name, role, person.externalId);
        const eligible = everyone.filter((person) => {
            const age = ageOn(person, rule.schoolAge ? schoolYearStart : ageDate);
            return !members.has(person) && !person.dateDeceased && age !== null && age >= min && age <= max
                && (rule.gender === undefined || person.gender?.toLowerCase() === genders[rule.gender]);
        });
        for (const person of eligible.sort((a, b) => rank(a).localeCompare(rank(b))).slice(0, rule.limit)) {
            members.add(person);
        }
    }
    for (const person of members) {
        const names = memberships.get(person) ?? new Set();
        names.add(group.name);
        memberships.set(person, names);
    }
}

function addPerson(person, family, envelope) {
    const address = family?.address ?? person.address ?? {};
    const identity = person.email || [envelope, person.firstName, person.middleName, person.lastName, person.birthYear];
    const externalId = createHash("sha256").update(JSON.stringify([seed, identity])).digest("hex").slice(0, 24);
    if (personIds.has(externalId)) {
        throw new Error(`Duplicate demo identity for ${person.firstName} ${person.lastName}`);
    }
    personIds.add(externalId);

    if (person.email && envelope) {
        donors.set(person.email, { person, envelope });
    }

    people.push([
        externalId, envelope, envelope, person.title, person.firstName, person.middleName, person.lastName,
        person.gender, address.line1, address.line2, address.city, address.state, address.zip, address.country,
        family?.contact?.phone?.home, person.phone, person.email, person.birthYear, person.birthMonth,
        person.birthDay, person.classification, ["", "Head of Household", "Spouse", "Child"][person.familyRole],
        family?.weddingDate?.slice(0, 10), [...(memberships.get(person) ?? [])].join(";"),
    ]);
}

for (const [index, family] of families.entries()) {
    const envelope = 1001 + index;
    for (const person of family.members) {
        addPerson(person, family, envelope);
    }
}

for (const person of individuals) {
    addPerson(person);
}

for (const giving of givingFamilies) {
    const donor = donors.get(giving.email);
    if (!donor) {
        throw new Error(`Missing demo family for ${giving.email}`);
    }
    const { person, envelope } = donor;
    const frequency = giving.frequency ?? "monthly";
    const schedule = { monthly: "Monthly", quarterly: "Quarterly", annual: "Once" }[frequency];
    const name = [person.lastName, person.firstName];

    for (const period of giving.pledge_years ?? Object.keys(years)) {
        const year = years[period];
        for (const pledge of giving.pledges) {
            pledges.push([...name, `${year}-01-01`, `${year}-12-31`, schedule, pledge.fund, pledge.annual, envelope]);
        }
    }

    for (const year of Object.values(years)) {
        for (let month = 1; month <= 12; month++) {
            const gives = frequency === "monthly"
                || (frequency === "quarterly" && (month - 1) % 3 === 0)
                || (frequency === "annual" && month === (giving.payment_month ?? 12));
            if (!gives || giving.skip_months?.includes(month)) {
                continue;
            }

            const first = new Date(Date.UTC(year, month - 1, 1));
            first.setUTCDate(1 + (7 - first.getUTCDay()) % 7);
            const date = first.toISOString().slice(0, 10);
            for (const payment of giving.payments) {
                payments.push([...name, date, payment.fund, "In Person", payment.amount, "Yes", envelope]);
            }
        }
    }
}

function writeCsv(file, header, rows) {
    const csv = [header, ...rows].map((row) => row.map((value) =>
        `"${String(value ?? "").replaceAll('"', '""')}"`
    ).join(",")).join("\n");
    writeFileSync(path.join(demo, "import-pack", file), `${csv}\n`);
}

writeCsv("people.csv", [
    "External Person ID", "Family ID", "Envelope", "Title", "First Name", "Middle Name", "Last Name",
    "Gender", "Address 1", "Address 2", "City", "State", "Zip", "Country", "Home Phone", "Mobile Phone",
    "Email", "Birth Year", "Birth Month", "Birth Day", "Classification", "Family Role", "Wedding Date", "Group",
], people);
writeCsv("giving-detail.csv", [
    "Last Name", "First Name", "Date", "Category", "Source", "Amount", "Tax Deductible", "Envelope Number",
], payments);
writeCsv("pledges.csv", [
    "Last Name", "First Name", "Pledge Start", "Pledge End", "Frequency", "Category", "Pledged Amount",
    "Envelope Number",
], pledges);
