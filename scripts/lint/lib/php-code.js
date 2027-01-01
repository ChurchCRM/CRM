/**
 * Returns PHP source with everything that is not executable code blanked out:
 * comments, string literals, heredocs, and inline HTML outside `<?php ... ?>`.
 * Newlines are kept, so line numbers in the result match the input.
 */
function stripNonCode(source) {
    const out = [];
    const blank = (text) => text.replace(/[^\n]/g, ' ');
    let i = 0;
    const n = source.length;

    // Inline HTML up to the next PHP open tag.
    const skipHtml = () => {
        const m = /<\?(php\b|=|)/g;
        m.lastIndex = i;
        const found = m.exec(source);
        const end = found ? found.index : n;
        out.push(blank(source.slice(i, end)));
        i = end;
        if (found) {
            out.push(found[0]);
            i += found[0].length;
        }
    };

    skipHtml();
    while (i < n) {
        const c = source[i];
        const rest = source.slice(i, i + 3);

        if (c === '?' && source[i + 1] === '>') {
            out.push('?>');
            i += 2;
            skipHtml();
            continue;
        }
        if (c === '#' && source[i + 1] === '[') {
            out.push('#[');
            i += 2;
            continue;
        }
        if (c === '#' || (c === '/' && source[i + 1] === '/')) {
            const m = /\?>|\r?\n/g;
            m.lastIndex = i;
            const found = m.exec(source);
            const end = found ? found.index : n;
            out.push(blank(source.slice(i, end)));
            i = end;
            continue;
        }
        if (c === '/' && source[i + 1] === '*') {
            const close = source.indexOf('*/', i + 2);
            const end = close === -1 ? n : close + 2;
            out.push(blank(source.slice(i, end)));
            i = end;
            continue;
        }
        if (c === "'" || c === '"') {
            let j = i + 1;
            while (j < n && source[j] !== c) {
                j += source[j] === '\\' ? 2 : 1;
            }
            const end = Math.min(j + 1, n);
            out.push(blank(source.slice(i, end)));
            i = end;
            continue;
        }
        if (rest === '<<<') {
            const m = /^<<<[ \t]*(["']?)([A-Za-z_]\w*)\1\r?\n/.exec(source.slice(i));
            if (m) {
                const closer = new RegExp(`\\n[ \\t]*${m[2]}\\b`, 'g');
                closer.lastIndex = i + m[0].length;
                const found = closer.exec(source);
                const end = found ? found.index + found[0].length : n;
                out.push(blank(source.slice(i, end)));
                i = end;
                continue;
            }
        }
        out.push(c);
        i++;
    }
    return out.join('');
}

module.exports = { stripNonCode };
