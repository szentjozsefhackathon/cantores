import { inlineWords, runsOf, textElement, wrapWords } from './booklet-markdown.js';
import { round } from './booklet-text.js';

/**
 * A quotation set as a picture: words over a photograph, beside it, beneath it,
 * or on their own.
 *
 * One drawing for the slide and the page. What differs is the frame: a slide's
 * is the whole screen and black, a page's is as wide as the text column, as
 * tall as it needs to be, and the paper itself. How it is set is stated whole by
 * App\Support\QuoteFields, so there are no defaults here.
 *
 * Words over a picture are set as a verse card is: sized by the frame rather
 * than by the text around it, gathered at the foot of the picture within its
 * lower half, on a darkening that fades out above them, each with a hard shadow.
 *
 * The words are never cut. A quotation too long for its frame is set smaller
 * until it fits, down to MIN_FIT, and only below that does it say it overflows.
 *
 * Everything up to quotePicture() is free of the DOM: widths arrive through an
 * injected `measure`, as in booklet-markdown.js.
 */

/** Multiples of the size the words are set at. */
const LINE_HEIGHT = 1.35;
const BLANK_LINE = 0.6;
const CITATION_SIZE = 0.52;
const CITATION_GAP = 0.36;

/** The source is told apart from the words by its face as well as its size. */
const CITATION_FONT = "'Inter'";

/** Words over a picture, as shares of the frame's shorter side. */
const CARD_SIZE = 0.056;
const CARD_PAD_X = 0.05;
const CARD_PAD_Y = 0.04;
const CARD_SHADOW = { x: 0.002, y: 0.003 };
const CARD_LINE_HEIGHT = 1.15;

/** How small card words may be set to stay in their half before they leave it. */
const CARD_MIN_FIT = 0.48;

/** How dark the corners are, beside how dark the ground behind the words is. */
const VIGNETTE = 0.48;

/** The air kept around the words, as a share of the frame's shorter side. */
const PADDING = 0.08;

/** How much of the frame a picture standing beside the words takes. */
const SIDE_SHARE = 0.46;

/** How little of the height a picture standing above the words may be left with. */
const ABOVE_MIN_SHARE = 0.35;

/** How small, beside the asked size, words may be set to fit. */
const MIN_FIT = 0.25;
const FIT_STEP = 0.95;

const INKS = { white: '#ffffff', black: '#000000', gold: '#f2d28b' };

const ACCENTS = { light: '#ff6b6b', dark: '#cc0000' };

/**
 * @typedef {object} QuoteSettings see App\Support\QuoteFields::DEFAULTS
 *
 * @param {object} options
 * @param {string} options.text one line of it per line of the quotation; a
 *   blank line sets two thoughts apart. Bold, italic, `<red>` and `<small>` as
 *   in any row of words
 * @param {QuoteSettings} options.quote
 * @param {{dataUri: string, width: number, height: number}|null} options.picture
 * @param {number} options.width the frame's
 * @param {number|null} options.height the frame's, or null for as tall as it needs
 * @param {number} [options.maxHeight] what a frame of no fixed height may grow to
 * @param {number} options.fontSize what a scale of one means where the
 *   words are not over a picture
 * @param {string|null} [options.ground] painted behind everything; null is paper
 * @param {(text: string, opts?: object) => number} options.measure told a
 *   `fontFamily` where the words are not in the quote's own face
 * @return {{svg: string, width: number, height: number, overflows: boolean}}
 */
export function quoteImage({ text, quote, picture, width, height, maxHeight = Infinity, fontSize, ground = null, measure }) {
    const citation = (quote.citation ?? '').trim();
    const worded = (text ?? '').trim() !== '' || citation !== '';
    const over = quote.layout === 'over';
    const limit = height ?? maxHeight;
    const pictureHeight = (forWidth) => (picture ? forWidth * picture.height / picture.width : 0);

    const ink = INKS[quote.ink] ?? (ground !== null || (over && picture) ? INKS.white : INKS.black);
    const type = {
        text: (text ?? '').trim(),
        citation,
        quote,
        fontSize: fontSize * quote.scale,
        ink,
        accent: ink === INKS.black ? ACCENTS.dark : ACCENTS.light,
        lineHeight: LINE_HEIGHT,
        position: quote.position === 'auto' ? 'middle' : quote.position,
        measure,
    };

    let frame = height;
    let pictureBox = null;
    let words = null;
    let shade = '';

    if (!worded) {
        frame = height ?? Math.min(limit, picture ? pictureHeight(width) : fontSize * LINE_HEIGHT);
        pictureBox = { x: 0, y: 0, width, height: frame };
    } else if (picture && over) {
        frame ??= Math.min(limit, pictureHeight(width));
        pictureBox = { x: 0, y: 0, width, height: frame };

        const card = cardWords(type, width, frame);

        words = card.words;
        shade = shadeMarkup(width, frame, card.panel, quote, card.words.position);
    } else if (!picture) {
        // On bare paper the words need no border of their own: the page has one.
        const bare = ground === null;

        frame ??= Math.min(limit, fitWords(type, width, limit).height);

        const pad = bare ? 0 : PADDING * Math.min(width, frame);

        words = { box: { x: pad, y: pad, width: width - 2 * pad, height: frame - 2 * pad } };
    } else if (quote.layout === 'above') {
        const gap = PADDING * Math.min(width, height ?? width);
        const side = ground === null ? 0 : gap;
        const foot = ground === null ? 0 : gap;
        const inner = width - 2 * side;
        const room = limit * (1 - ABOVE_MIN_SHARE) - gap - foot;
        const laid = fitWords(type, inner, room);
        const tall = frame === null
            ? Math.min(pictureHeight(width), limit - laid.height - gap - foot)
            : frame - laid.height - gap - foot;

        pictureBox = { x: 0, y: 0, width, height: Math.max(tall, 0) };
        frame ??= pictureBox.height + gap + laid.height;
        words = { box: { x: side, y: pictureBox.height + gap, width: inner, height: laid.height }, laid };
    } else {
        const share = width * SIDE_SHARE;
        const gap = PADDING * Math.min(width - share, height ?? width);
        const edge = ground === null ? 0 : gap;
        const inner = width - share - gap - edge;

        if (frame === null) {
            frame = Math.min(limit, Math.max(pictureHeight(share), fitWords(type, inner, limit).height));
        }

        const onLeft = quote.layout === 'left';

        pictureBox = { x: onLeft ? 0 : width - share, y: 0, width: share, height: frame };
        words = { box: { x: onLeft ? share + gap : edge, y: edge, width: inner, height: frame - 2 * edge } };
    }

    const laid = words ? (words.laid ?? fitWords(type, words.box.width, words.box.height)) : null;
    const parts = [
        ground === null ? '' : rect(0, 0, width, frame, ground),
        picture && pictureBox ? pictureMarkup(picture, pictureBox, quote) : '',
        shade,
        laid ? wordsMarkup(laid, words.box, { ...type, ...words }) : '',
    ];

    return {
        svg: `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" `
            + `viewBox="0 0 ${round(width)} ${round(frame)}" width="${round(width)}" height="${round(frame)}">${parts.join('')}</svg>`,
        width,
        height: frame,
        overflows: laid ? laid.height > words.box.height + 1 : false,
    };
}

/**
 * Where words over a picture go: in the half they stand at — more of it when
 * they were asked to be larger — and beyond it only once they would otherwise
 * be too small to read.
 */
function cardWords(type, width, height) {
    const side = Math.min(width, height);
    const position = type.quote.position === 'auto' ? 'bottom' : type.quote.position;
    const card = { ...type, fontSize: side * CARD_SIZE * type.quote.scale, lineHeight: CARD_LINE_HEIGHT };
    const box = { x: side * CARD_PAD_X, y: side * CARD_PAD_Y, width: width - 2 * side * CARD_PAD_X, height: height - 2 * side * CARD_PAD_Y };
    const half = position === 'middle' ? box.height : Math.min(box.height, height / 2 * Math.max(1, type.quote.scale) - box.y);

    let laid = fitWords(card, box.width, half, 1, CARD_MIN_FIT);

    if (laid.height > half || laid.widest > box.width) {
        laid = fitWords(card, box.width, box.height, CARD_MIN_FIT);
    }

    return {
        words: { box, laid, position, shadow: { x: side * CARD_SHADOW.x, y: side * CARD_SHADOW.y } },
        panel: Math.min(height, Math.max(height / 2, laid.height + 2 * box.y)),
    };
}

/** The face a quote is set in, quoted as everything else here names one. */
function quoteFont(quote) {
    return `'${quote.font}'`;
}

/** Every face a quote needs loaded before it is measured, and embedded where it is printed. */
export function quoteFonts(quote) {
    return [quoteFont(quote), CITATION_FONT];
}

/** The measurer quoteImage() asks for, given what makes one for a single face. */
export function quoteMeasurer(quote, fontSize, measurerFor) {
    const own = measurerFor(quoteFont(quote), fontSize);
    const citation = measurerFor(CITATION_FONT, fontSize);

    return (text, opts = {}) => (opts.fontFamily === CITATION_FONT ? citation : own)(text, opts);
}

/**
 * The words laid out at the largest size, no larger than asked for, at which
 * they fit — both down the box and, word by word, across it.
 */
function fitWords(type, width, height, from = 1, least = MIN_FIT) {
    let scale = from;
    let laid = layWords(type, width, scale);

    while (scale > least && (laid.height > height || laid.widest > width)) {
        scale = Math.max(least, scale * FIT_STEP);
        laid = layWords(type, width, scale);
    }

    return laid;
}

function layWords({ text, citation, quote, fontSize, lineHeight, measure }, width, scale) {
    const size = fontSize * scale;
    const lines = [];
    let y = 0;
    let widest = 0;

    const add = (source, at, style, fontFamily = null) => {
        const face = fontFamily === null ? {} : { fontFamily };
        const measured = (word, opts = {}) => measure(word, { ...opts, ...face, fontSize: at * (opts.fontSize ?? 1) });

        wrapWords(inlineWords(source, style), width, measured).forEach((line) => {
            const runs = runsOf(line, measured);
            const last = runs[runs.length - 1];
            const lineWidth = last ? last.x + measured(last.text, last) : 0;

            lines.push({ runs, width: lineWidth, size: at, fontFamily, baseline: y + at * lineHeight * 0.76 });
            widest = Math.max(widest, lineWidth);
            y += at * lineHeight;
        });
    };

    if (text !== '') {
        text.replace(/\r\n?/g, '\n').split('\n').forEach((line) => {
            if (line.trim() === '') {
                y += size * BLANK_LINE;

                return;
            }

            add(line, size, { bold: !!quote.bold, italic: !!quote.italic });
        });
    }

    if (citation !== '') {
        y += text === '' ? 0 : size * CITATION_GAP;
        add(citation, size * CITATION_SIZE, { bold: false, italic: false }, CITATION_FONT);
    }

    return { lines, height: y, widest };
}

function wordsMarkup(laid, box, { quote, position, ink, accent, shadow = null }) {
    const slack = Math.max(0, box.height - laid.height);
    const top = box.y + { top: 0, middle: slack / 2, bottom: slack }[position];

    return laid.lines.flatMap((line) => {
        const spare = box.width - line.width;
        const left = box.x + { left: 0, center: spare / 2, right: spare }[quote.align];

        const draw = (dx, dy, fill, color) => line.runs.map((run) => textElement(run.text, left + run.x + dx, top + line.baseline + dy, {
            fontFamily: line.fontFamily ?? quoteFont(quote),
            fontSize: line.size * (run.fontSize ?? 1),
            fill,
            bold: run.bold,
            italic: run.italic,
            color: run.color ? color : null,
        }));
        const cast = ink === INKS.black ? INKS.white : INKS.black;

        return [...(shadow ? draw(shadow.x, shadow.y, cast, cast) : []), ...draw(0, 0, ink, accent)];
    }).join('');
}

/**
 * The picture in its box: filling it, with whatever does not fit cropped around
 * the point it was told to keep, or standing whole inside it.
 *
 * Cropped by a nested <svg> whose viewBox is the part that shows, which needs no
 * clip path and so no id that two pictures in one document could share.
 */
function pictureMarkup(picture, box, quote) {
    if (!(box.width > 0) || !(box.height > 0)) { return ''; }

    const crop = quote.fit === 'cover' ? cropOf(picture, box, quote) : null;
    const viewBox = crop ?? { x: 0, y: 0, width: picture.width, height: picture.height };

    return `<svg x="${round(box.x)}" y="${round(box.y)}" width="${round(box.width)}" height="${round(box.height)}" `
        + `viewBox="${round(viewBox.x)} ${round(viewBox.y)} ${round(viewBox.width)} ${round(viewBox.height)}" `
        + `preserveAspectRatio="xMidYMid meet" overflow="hidden">`
        + `<image x="0" y="0" width="${picture.width}" height="${picture.height}" preserveAspectRatio="none" `
        + `href="${picture.dataUri}" xlink:href="${picture.dataUri}"/></svg>`;
}

/** The part of a picture that fills a box, in the picture's own pixels. */
export function cropOf(picture, box, { focusX = 50, focusY = 50 } = {}) {
    const scale = Math.max(box.width / picture.width, box.height / picture.height);
    const width = box.width / scale;
    const height = box.height / scale;

    return {
        x: (picture.width - width) * focusX / 100,
        y: (picture.height - height) * focusY / 100,
        width,
        height,
    };
}

/**
 * The darkening that lets words be read off a photograph: even behind words in
 * the middle, and otherwise growing from nothing, at the top of the panel they
 * stand in, to its full strength at the edge — with the corners a little darker
 * all round, so the rest of the picture keeps its light.
 *
 * Gradients are named by everything they are made of, so two quotes in one
 * document share a name only where they share the gradient.
 */
function shadeMarkup(width, height, panel, quote, position) {
    if (!(quote.shade > 0)) { return ''; }

    const opacity = round(quote.shade / 100);
    const ink = quote.ink === 'black' ? '#ffffff' : '#000000';
    const tone = ink.slice(1);
    const size = [width, height].map((side) => String(round(side)).replace('.', '_')).join('x');
    const vignette = `quote-vignette-${size}-${tone}`;
    const centre = `cx="${round(width / 2)}" cy="${round(height / 2)}" r="${round(Math.hypot(width, height) / 2)}"`;
    const stops = [[0.35, 0], [0.51, 0.16], [0.675, 0.5], [0.84, 0.84], [1, 1]]
        .map(([at, strength]) => `<stop offset="${at}" stop-color="${ink}" stop-opacity="${strength}"/>`)
        .join('');

    const corners = `<defs><radialGradient id="${vignette}" gradientUnits="userSpaceOnUse" ${centre}>${stops}</radialGradient></defs>`
        + rect(0, 0, width, height, `url(#${vignette}) none`, round(quote.shade / 100 * VIGNETTE));

    if (position === 'middle') {
        return corners + rect(0, 0, width, height, ink, opacity);
    }

    const atTop = position === 'top';
    const id = `quote-shade-${position}-${tone}`;

    return corners
        + `<defs><linearGradient id="${id}" x1="0" y1="${atTop ? 1 : 0}" x2="0" y2="${atTop ? 0 : 1}">`
        + `<stop offset="0" stop-color="${ink}" stop-opacity="0"/>`
        + `<stop offset="1" stop-color="${ink}" stop-opacity="1"/>`
        + `</linearGradient></defs>`
        + rect(0, atTop ? 0 : round(height - panel), width, panel, `url(#${id}) ${ink}`, opacity);
}

function rect(x, y, width, height, fill, opacity = null) {
    return `<rect x="${x}" y="${y}" width="${round(width)}" height="${round(height)}" fill="${fill}"`
        + `${opacity === null ? '' : ` fill-opacity="${opacity}"`}/>`;
}

/**
 * The picture itself, fetched once however many times it is drawn, and inlined
 * because an exported page is drawn where there is no network and no session.
 *
 * @type {Map<string, Promise<{dataUri: string, width: number, height: number}>>}
 */
const pictures = new Map();

export function quotePicture(url) {
    if (!url) { return Promise.resolve(null); }

    if (!pictures.has(url)) {
        pictures.set(url, fetchPicture(url).catch((e) => {
            // Not kept, so the next drawing asks again.
            pictures.delete(url);

            throw e;
        }));
    }

    return pictures.get(url);
}

async function fetchPicture(url) {
    const response = await fetch(url, { credentials: 'same-origin' });

    if (!response.ok) { throw new Error(`picture request failed with ${response.status}`); }

    const blob = await response.blob();
    const dataUri = await new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(blob);
    });

    return await new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => resolve({ dataUri, width: img.naturalWidth, height: img.naturalHeight });
        img.onerror = () => reject(new Error('the picture cannot be read'));
        img.src = dataUri;
    });
}
