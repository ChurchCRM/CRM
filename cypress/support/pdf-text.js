/**
 * Every stream in a PDF, inflated. Page content is zlib-compressed by FPDF, so
 * each `stream ... endstream` block is inflated with the browser's
 * DecompressionStream; blocks that are not page content (fonts, images) match
 * none of the drawing operators below and drop out on their own.
 *
 * @param {string} binaryBody a cy.request() body fetched with encoding "binary"
 * @returns {Promise<string[]>}
 */
const streamContents = (binaryBody) => {
    const bytes = Uint8Array.from(binaryBody, (c) => c.charCodeAt(0));
    const decoder = new TextDecoder("latin1");
    const blocks = [];
    const streamStart = /stream\r?\n/g;
    let match;
    while ((match = streamStart.exec(binaryBody)) !== null) {
        const dict = binaryBody.slice(Math.max(0, match.index - 200), match.index);
        const length = /\/Length (\d+)/.exec(dict);
        if (length === null) {
            continue;
        }
        const start = match.index + match[0].length;
        const end = start + Number(length[1]);
        blocks.push({ data: bytes.subarray(start, end), compressed: /FlateDecode/.test(dict) });
        streamStart.lastIndex = end;
    }

    const inflate = async ({ data, compressed }) => {
        if (!compressed) {
            return decoder.decode(data);
        }
        try {
            const inflated = new Blob([data]).stream().pipeThrough(new DecompressionStream("deflate"));
            return decoder.decode(await new Response(inflated).arrayBuffer());
        } catch (error) {
            return "";
        }
    };

    return Promise.all(blocks.map(inflate));
};

const unescapeText = (text) => text.replace(/\\([\\()])/g, "$1");

// mPDF draws "fi", "ff" and the like as one ligature glyph; read them back as letters.
const LIGATURES = { "\uFB00": "ff", "\uFB01": "fi", "\uFB02": "fl", "\uFB03": "ffi", "\uFB04": "ffl", "\uFB05": "st", "\uFB06": "st" };

// FPDF writes Latin-1. mPDF in utf-8 mode writes UTF-16BE, and letter-spacing
// splits one line across a TJ array.
const decodePdfText = (text) => {
    const value = unescapeText(text);
    if (value.length < 2 || value.length % 2 !== 0) {
        return value;
    }
    const pairs = value.length / 2;
    let utf16 = 0;
    for (let i = 0; i < value.length; i += 2) {
        if (value.charCodeAt(i) < 0x20) {
            utf16++;
        }
    }
    if (utf16 / pairs < 0.8) {
        return value;
    }
    let out = "";
    const start = value.charCodeAt(0) === 0xfe && value.charCodeAt(1) === 0xff ? 2 : 0;
    for (let i = start; i < value.length; i += 2) {
        out += String.fromCharCode((value.charCodeAt(i) << 8) | value.charCodeAt(i + 1));
    }
    return out.replace(/[\uFB00-\uFB06]/g, (ligature) => LIGATURES[ligature]);
};

const TEXT_OPERATOR = /\[((?:\\.|[^\\\]])*)\]\s*TJ|\(((?:\\.|[^\\)])*)\)\s*Tj/g;

const textLines = (content) => {
    const lines = [];
    for (const match of content.matchAll(TEXT_OPERATOR)) {
        if (match[1] !== undefined) {
            const line = Array.from(match[1].matchAll(/\(((?:\\.|[^\\)])*)\)/g), ([, text]) => decodePdfText(text)).join("");
            if (line !== "") {
                lines.push(line);
            }
        } else {
            lines.push(decodePdfText(match[2]));
        }
    }
    return lines;
};

/**
 * Text drawn into a PDF, one entry per Tj or TJ run. An FPDF Cell() is one
 * entry. An mPDF line is one entry, including a letter-spaced heading.
 *
 * @param {string} binaryBody a cy.request() body fetched with encoding "binary"
 * @returns {Promise<string[]>}
 */
export const pdfText = (binaryBody) =>
    streamContents(binaryBody).then((contents) => contents.flatMap(textLines));

export const pdfTextFlow = (binaryBody) => pdfText(binaryBody).then((lines) => lines.join(" ").replace(/\s+/g, " ").trim());

const PLACED_OPERATOR =
    /(?<![\w/])([qQ])(?=\s)|([-\d.]+) [-\d.]+ [-\d.]+ ([-\d.]+) ([-\d.]+) ([-\d.]+) cm|([-\d.]+) ([-\d.]+) Td|\[((?:\\.|[^\\\]])*)\]\s*TJ|\(((?:\\.|[^\\)])*)\)\s*Tj|\/I\d+ Do/g;

const placedItems = (content) => {
    const items = [];
    const saved = [];
    let [scaleX, scaleY, moveX, moveY] = [1, 1, 0, 0];
    let at = [0, 0];
    for (const match of content.matchAll(PLACED_OPERATOR)) {
        const [operator, stack, a, d, e, f, x, y, array, single] = match;
        if (stack === "q") {
            saved.push([scaleX, scaleY, moveX, moveY]);
        } else if (stack === "Q") {
            [scaleX, scaleY, moveX, moveY] = saved.pop() ?? [1, 1, 0, 0];
        } else if (a !== undefined) {
            [scaleX, scaleY, moveX, moveY] = [scaleX * a, scaleY * d, scaleX * e + moveX, scaleY * f + moveY];
        } else if (x !== undefined) {
            at = [Number(x), Number(y)];
        } else if (operator.endsWith("Do")) {
            items.push({ image: true, x: moveX, y: moveY, width: scaleX, height: scaleY });
        } else {
            const text =
                array !== undefined
                    ? Array.from(array.matchAll(/\(((?:\\.|[^\\)])*)\)/g), ([, part]) => decodePdfText(part)).join("")
                    : decodePdfText(single);
            if (text.trim() !== "") {
                items.push({ text, x: scaleX * at[0] + moveX, y: scaleY * at[1] + moveY, scale: scaleX });
            }
        }
    }
    return items;
};

/**
 * Each page's text lines and images where they print, top first. A line is `{ text, x, y, scale }`
 * at its baseline, an image `{ image: true, x, y, width, height }` from its bottom left corner, in
 * PDF points from the bottom left of the page. `scale` is below 1 when mPDF shrank a positioned
 * block to fit its box.
 *
 * @param {string} binaryBody a cy.request() body fetched with encoding "binary"
 * @returns {Promise<Array<Array<object>>>}
 */
export const pdfPages = (binaryBody) =>
    streamContents(binaryBody).then((contents) =>
        contents
            .map(placedItems)
            .filter((items) => items.some(({ text }) => text !== undefined))
            .map((items) => items.sort((first, second) => second.y - first.y || first.x - second.x)),
    );

/**
 * Text drawn into a PDF in reading order: each page top to bottom, left to right on a line.
 *
 * @param {string} binaryBody a cy.request() body fetched with encoding "binary"
 * @returns {Promise<string[]>}
 */
export const pdfReadingText = (binaryBody) =>
    pdfPages(binaryBody).then((pages) => pages.flatMap((items) => items.flatMap(({ text }) => (text === undefined ? [] : [text]))));

/**
 * How many rectangles mPDF filled with one colour, such as shaded table cells.
 *
 * @param {string} binaryBody a cy.request() body fetched with encoding "binary"
 * @param {string} rgb the PDF colour operands, e.g. "0.784 0.784 0.784"
 * @returns {Promise<number>}
 */
export const pdfFillCount = (binaryBody, rgb) =>
    streamContents(binaryBody).then(
        (contents) =>
            Array.from(contents.join("\n").matchAll(/(?<![\d.])([\d.]+ [\d.]+ [\d.]+) rg\s+[-\d. ]+ re f/g)).filter(
                ([, fill]) => fill === rgb,
            ).length,
    );

/**
 * Where FPDF or mPDF drew each line of text and each image, in drawing order, in PDF
 * points from the bottom left of the page: a line as `{ text, x, y }` at its
 * baseline, an image as `{ image: true, x, y, width, height }` from its bottom
 * left corner. A booklet sheet shifts its right-hand page across, so compare
 * x only between items on the same page.
 *
 * @param {string} binaryBody a cy.request() body fetched with encoding "binary"
 * @returns {Promise<Array<object>>}
 */
export const pdfDrawing = (binaryBody) =>
    streamContents(binaryBody).then((contents) =>
        contents.flatMap((content) =>
            Array.from(
                content.matchAll(
                    /BT ([\d.]+) ([\d.]+) Td\s+\(((?:\\.|[^\\)])*)\) Tj|q ([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm \/I\d+ Do/g,
                ),
                ([, x, y, text, width, height, imageX, imageY]) =>
                    text === undefined
                        ? { image: true, x: Number(imageX), y: Number(imageY), width: Number(width), height: Number(height) }
                        : { text: decodePdfText(text), x: Number(x), y: Number(y) },
            ),
        ),
    );
