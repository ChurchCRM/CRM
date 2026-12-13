const fs = require('node:fs');

function appendReleaseSummary(feed, version, release) {
    if (!/^\d+\.\d+\.\d+$/.test(version) || release.isDraft || release.isPrerelease || !release.publishedAt) {
        return false;
    }
    if (!Array.isArray(feed.releases)) {
        throw new Error('release-summary.json must contain a releases array');
    }
    if (feed.releases.some((entry) => entry.version === version)) {
        return false;
    }

    const sections = (release.body ?? '').replace(/\r\n/g, '\n').split(/^## /m);
    const summary = sections.find((section) => /^Upgrade Summary[ \t]*\n/.test(section));
    const lines = summary?.split('\n').slice(1).map((line) => line.trim()).filter(Boolean) ?? [];
    if (lines.at(-1) === '---') {
        lines.pop();
    }
    const security = lines.shift()?.match(/^\*\*Security fixes:\*\* (yes|no)$/i)?.[1].toLowerCase();
    if (!security || lines.length < 2 || lines.length > 4 || !lines.every((line) => /^[-*] \S/.test(line))) {
        throw new Error(`Release ${version} needs an Upgrade Summary in its release notes with a Security fixes line and 2 to 4 headline bullets`);
    }

    feed.releases.push({
        version,
        date: new Date(release.publishedAt).toISOString().slice(0, 10),
        security: security === 'yes',
        headlines: lines.map((line) => line.slice(2)),
    });
    return true;
}

if (require.main === module) {
    try {
        const [version, feedPath] = process.argv.slice(2);
        const release = JSON.parse(fs.readFileSync(0, 'utf8'));
        const feed = JSON.parse(fs.readFileSync(feedPath, 'utf8'));
        if (appendReleaseSummary(feed, version, release)) {
            fs.writeFileSync(feedPath, `${JSON.stringify(feed, null, 2)}\n`);
        }
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}

module.exports = { appendReleaseSummary };
