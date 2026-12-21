import { renderAretino, splitRowSVGs } from '@aretino-chant/core';

import { canvasMeasurer, chordproBookletBlocks } from './booklet-chordpro.js';
import { displayChord } from './chordpro-notation.js';
import { appendEntryRegions } from './booklet-hover.js';
import { packPages } from './booklet-flow.js';
import { mmToPx, pageGeometry, pxToMm } from './booklet-geometry.js';
import { markdownRows } from './booklet-markdown.js';
import { withAbcMeasuring } from './measuring-room.js';
import { fileSettings, layoutWidthFor, resolveSettings, textSettings } from './booklet-settings.js';
import { textRowSvg } from './booklet-text.js';
import { enginesReady } from './music-engines.js';
import { ABC_LYRIC_FIRST_SKIP_MIN, ABC_LYRIC_SKIP_MIN, abcChordFontLine, abcHideChordsLine, abcLyricFontLines, abcMixin, hungarianChordsToAbc } from './score-editor-abc.js';
import { aretinoMixin } from './score-editor-aretino.js';
import { chordproMixin, parseChordproSong } from './score-editor-chordpro.js';
import { gabcMixin } from './score-editor-gabc.js';
import { printedSource } from './score-editor-pages.js';
import { quoteFonts, quoteImage, quoteMeasurer, quotePicture } from './quote-image.js';
import { arrangeSections } from './score-sections.js';
import { ensureFontsLoaded, injectWebFontsIntoSvg } from './svg-fonts.js';
import { sliceRenderedSvg, svgHeight } from './svg-slice.js';
import { stackSvgs } from './svg-stack.js';

export { scopeLiftedMarkup } from './svg-slice.js';

/**
 * Turning a list of scores into pages.
 *
 * Every score is re-engraved here, at the booklet's width and size, rather than
 * reused from whatever the score editor last drew — which is the only way a
 * booklet can promise that a Gregorian antiphon and a guitar sheet come out the
 * same size on the same sheet.
 *
 * The three engraved formats can all be persuaded to emit their music one staff
 * line at a time, and ChordPro is drawn a row at a time by booklet-chordpro.js.
 * That is what makes flowing possible: a page is filled with blocks, not with
 * whole scores.
 */

const SVG_NS = 'http://www.w3.org/2000/svg';

/** Declared on every lifted fragment: exsurge draws its glyphs with xlink:href. */
const XLINK_NS = 'http://www.w3.org/1999/xlink';

/** Space above a score that is not the first thing on its page. */
const SCORE_GAP_MM = 3;

/**
 * Space between a heading and the first system cut out of an uploaded page.
 *
 * Only an uploaded score needs this. The four engines all draw their first staff
 * standing well off the top of their own fragment — abc2svg by a whole staff
 * separation — and a gap laid on top of that is air a booklet page cannot spare.
 * A cut system has no such air: ScorePageBander trims it to a third of a staff
 * space, and a heading set straight onto that reads as a collision.
 *
 * Scaled with the booklet's heading size, like the air around a rubric's
 * headings: the gap is part of how loudly a heading speaks, and a heading taken
 * down to half its size wants the space under it taken down too.
 */
const TITLE_GAP_MM = 1.5;

/**
 * Space between two systems cut out of the same uploaded page.
 *
 * The engraver's own spacing was trimmed away with the margins, so it has to be
 * restated here — and restated in millimetres rather than in source pixels,
 * because the point of cutting the page up is that its systems now answer to the
 * booklet's spacing rather than to the paper they were engraved for.
 */
const STRIP_GAP_MM = 3;

/**
 * A heading is set at the lyric size, told apart by its weight alone — times
 * whatever the booklet's own heading scale says, which is how a heading is made
 * to stop shouting on a small page.
 */
const TITLE_SIZE_FACTOR = 1;
const VARIATION_SIZE_FACTOR = 0.82;

/**
 * The collections a music can be looked up in are set smaller than the name
 * they follow: a reference read off the page once, not part of the heading.
 */
const REFERENCE_SIZE_FACTOR = 0.72;
const PAGE_NUMBER_SIZE_FACTOR = 0.62;

/**
 * How far above the paper's edge the page number's baseline sits, at least.
 *
 * Office printers cannot ink the outer 4–6 mm of a sheet, and a PDF with
 * anything drawn there is shrunk to fit by the print dialog — the whole booklet
 * comes out at 96 % because of one digit. So the number keeps clear of that
 * strip whatever the margin is, and only moves further in on a generous one.
 */
const PAGE_NUMBER_MIN_INSET_MM = 8;

/**
 * A rubric is set at the lyric size, so a paragraph between two scores reads as
 * loudly as the lyrics beside it — times whatever the booklet's own text scale
 * says, and whatever the row says on top of that.
 */
const TEXT_SIZE_FACTOR = 1;

/**
 * A quotation is there to be dwelt on, so it is set larger than the lyrics —
 * times whatever its own scale says.
 */
const QUOTE_SIZE_FACTOR = 1.4;

/** How much of the page's height a quote picture may take at most. */
const QUOTE_MAX_HEIGHT = 0.98;

const VARIATION_COLOR = '#555555';

/**
 * @typedef {object} BookletEntry
 * @property {number} id the booklet_scores row
 * @property {'score'|'text'|'file'|'quote'} kind
 * @property {string|null} slot the slot heading, when this entry opens one
 * @property {string|null} music the music's own name, under a shared slot
 * @property {string|null} variation the score's variation name, when asked for
 * @property {string} format
 * @property {string} content
 * @property {string} text Markdown, for a text entry
 * @property {object} settings the score's own settings column
 * @property {object|null} override booklet_scores.settings_override
 * @property {boolean} startOnNewPage
 * @property {boolean} joinsPrevious printed as part of the entry above it
 */

/**
 * Render a whole booklet.
 *
 * @param {BookletEntry[]} entries
 * @param {object} rawGeometry Booklet::geometry() as it arrives from PHP
 * @param {HTMLElement} host an off-screen but laid-out element, for measuring
 * @returns {Promise<{pages: SVGElement[], fonts: string[]}>}
 */
export async function renderBooklet(entries, rawGeometry, host) {
    const geometry = pageGeometry(rawGeometry);
    const blocks = [];
    const fonts = new Set([geometry.textFont]);

    await enginesReady();
    await ensureFontsLoaded(bookletFonts(entries, geometry), geometry.lyricSizePx);

    const cache = entryCache.begin();

    for (const entry of entries) {
        const built = await cache.blocksOf(entry, geometry, host);

        built.fonts.forEach((font) => fonts.add(font));

        if (entry.joinsPrevious && blocks.length > 0 && built.blocks.length > 0) {
            blocks[blocks.length - 1].joinsNext = true;
        }

        built.blocks.forEach((block) => blocks.push({ ...block, entryId: entry.id }));
    }

    cache.end();

    const pages = packPages(blocks, geometry.contentHeightPx)
        .map((page, index, all) => composePage(page, geometry, index + 1, all.length));

    return { pages, fonts: Array.from(fonts) };
}

/**
 * Whatever one entry contributes, whichever of the four kinds it is.
 */
async function buildEntryBlocks(entry, geometry, host) {
    if (entry.kind === 'text') {
        return buildTextBlocks(entry, geometry);
    }

    if (entry.kind === 'file') {
        return buildFileBlocks(entry, geometry);
    }

    if (entry.kind === 'quote') {
        return buildQuoteBlocks(entry, geometry);
    }

    return buildScoreBlocks(entry, geometry, host);
}

/**
 * Render a booklet as a scroll rather than as pages: one drawing per entry, each
 * exactly as tall as what it holds.
 *
 * This is the same booklet — the same engraving at the same unified sizes, from
 * the same payload — with the one thing a phone has no use for taken away. A
 * page break is an answer to a sheet of paper running out, and a screen does not
 * run out; it scrolls. So nothing is packed and nothing is padded, and every
 * entry comes back on its own so the reader can be given a handle on it: a
 * toolbar of its own, and a full screen of its own.
 *
 * @param {BookletEntry[]} entries
 * @param {object} rawGeometry the reader's own geometry, measured off the screen
 * @param {HTMLElement} host an off-screen but laid-out element, for measuring
 * @returns {Promise<{items: Array<{id: number, svg: SVGElement}>, fonts: string[]}>}
 */
export async function renderBookletFlow(entries, rawGeometry, host) {
    const geometry = pageGeometry(rawGeometry);
    const fonts = new Set([geometry.textFont]);
    const items = [];

    await enginesReady();
    await ensureFontsLoaded(bookletFonts(entries, geometry), geometry.lyricSizePx);

    const cache = entryCache.begin();

    for (const [i, entry] of entries.entries()) {
        const built = await cache.blocksOf(entry, geometry, host);

        built.fonts.forEach((font) => fonts.add(font));

        // Joined entries share a card, so the margin between them is dropped.
        const joinsAbove = i > 0 && !!entry.joinsPrevious;
        const joinedBelow = !!entries[i + 1]?.joinsPrevious;
        const edges = `${joinsAbove}|${joinedBelow}`;

        // Composed once per engraving and handed back as the same element, so
        // a reader can tell the drawings that moved from the ones that did not.
        built.flowSvgs ??= {};
        built.flowSvgs[edges] ??= composeFlowItem(built.blocks, geometry, { joinsAbove, joinedBelow });

        items.push({ id: entry.id, svg: built.flowSvgs[edges] });
    }

    cache.end();

    return { items, fonts: Array.from(fonts) };
}

/**
 * Every entry's blocks from the last render, kept for the next one.
 *
 * A booklet flows, so a change to one score can move every page after it — but
 * it cannot change how any other score is engraved. An entry's blocks depend on
 * nothing but the entry and the geometry, so the scores nobody touched are
 * packed again from the blocks they already had, and only the one that moved is
 * sent back through its engraver. That is the difference between a nudge
 * costing one score's engraving and costing the whole booklet's.
 *
 * Keyed by the entry and the geometry as they stand, written down whole, so that
 * anything that could change a block — a setting, a heading, the page width —
 * is a different key. Only what the last render used is kept: a booklet is
 * edited a knob at a time, and yesterday's engravings are never asked for again.
 *
 * Exported for testing, with the engraver and the parser handed in.
 *
 * @param {(entry: BookletEntry, geometry: object, host: HTMLElement) => Promise<{blocks: Array<object>, fonts: string[], complete?: boolean}>} build
 * @param {(markup: string) => Element} parse
 */
export function createEntryCache(build, parse) {
    let kept = new Map();

    return {
        begin() {
            const used = new Map();

            return {
                async blocksOf(entry, geometry, host) {
                    const key = JSON.stringify([entry, geometry]);
                    let built = used.get(key) ?? kept.get(key);

                    if (!built) {
                        built = await build(entry, geometry, host);

                        // Parsed once here rather than on every page it is
                        // composed onto: stackSvgs copies what it is given.
                        built.blocks.forEach((block) => { block.element = parse(block.svg); });
                    }

                    // A file whose systems did not all arrive is drawn with the
                    // ones that did, and asked for again next time.
                    if (built.complete !== false) {
                        used.set(key, built);
                    }

                    return built;
                },

                end() {
                    kept = used;
                },
            };
        },
    };
}

const entryCache = createEntryCache(buildEntryBlocks, parseSvg);

/**
 * One entry's blocks, stacked down a drawing of their own exact height.
 *
 * Packed with no height to run out of, so the blocks land in order with their
 * own leading and nothing is broken across anything. An entry that asked to
 * start a fresh page asks for nothing here: it is already on a surface of its
 * own.
 */
function composeFlowItem(blocks, geometry, { joinsAbove = false, joinedBelow = false } = {}) {
    const top = joinsAbove ? (blocks[0]?.spaceBefore ?? 0) : geometry.marginPx;
    const bottom = joinedBelow ? 0 : geometry.marginPx;
    const packed = packPages(blocks, Number.POSITIVE_INFINITY);
    const items = packed.flatMap((page) => page.items);
    const height = packed.reduce((total, page) => total + page.height, 0);

    const fragments = [];
    const placements = [];

    items.forEach(({ block, y }) => {
        fragments.push(block.element ?? parseSvg(block.svg));
        placements.push({ x: geometry.marginPx, y: top + y, scale: block.scale ?? 1 });
    });

    const boxHeight = height + top + bottom;

    const { svg } = stackSvgs(fragments, {
        placements,
        viewBox: { x: 0, y: 0, w: geometry.pageWidthPx, h: boxHeight },
    });

    svg.setAttribute('width', String(geometry.pageWidthPx));
    svg.setAttribute('height', String(boxHeight));

    const background = document.createElementNS(SVG_NS, 'rect');
    background.setAttribute('x', '0');
    background.setAttribute('y', '0');
    background.setAttribute('width', String(geometry.pageWidthPx));
    background.setAttribute('height', String(boxHeight));
    background.setAttribute('fill', '#ffffff');
    svg.insertBefore(background, svg.firstChild);

    return svg;
}

/**
 * Everything one score contributes: what is said above it, and its music.
 *
 * Exported for testing: everything up to page composition is free of the DOM,
 * so the block-building half can be checked against the real renderers.
 */
export async function buildScoreBlocks(entry, geometry, host) {
    const format = entry.format;
    const defaults = formatDefaults(format);
    const resolved = resolveSettings(format, defaults, entry.settings ?? {}, geometry, entry.override);
    const { layoutWidthPx, scale } = layoutWidthFor(format, resolved, geometry);

    const fonts = [fontOf(format, resolved, geometry)];
    const blocks = [];

    // Every heading line the entry still carries — the row's switches decide
    // which those are, and headingBlocks drops the ones that came through empty.
    headingBlocks(entry, geometry).forEach((block) => blocks.push(block));

    const music = await musicBlocks(format, entry, resolved, layoutWidthPx, geometry, host);

    music.forEach((block, i) => {
        // Scaled on what the renderer actually produced, not on what it was
        // asked for. A renderer may overshoot — Aretino grows its viewBox when a
        // long word runs past the page edge — and a block wider than the content
        // box would print into the margin.
        const blockScale = fitScale(block.svg, scale, geometry.contentWidthPx);

        blocks.push({
            height: block.height * blockScale,
            svg: block.svg,
            scale: blockScale,
            // Nothing is added under a heading: see TITLE_GAP_MM, which an
            // engraved score has no use for.
            spaceBefore: (block.spaceBefore ?? 0) * blockScale
                + (i === 0 && blocks.length === 0 ? openingGapPx(entry) : 0),
            keepWithNext: block.keepWithNext ?? false,
            startsScore: i === 0 && blocks.length === 0,
            breakBefore: i === 0 && blocks.length === 0 ? !!entry.startOnNewPage : false,
        });
    });

    return { blocks, fonts };
}

/**
 * What is said above a score: the slot in the service, the music's own name
 * where the slot holds several, and the variation someone asked to see named.
 *
 * Every one of them moves with the music it names, whatever else happens.
 *
 * Where the music can be looked up — the collections it stands in, and its
 * number in each — is not a line but a tail: it is set small, and never bold, at
 * the end of whichever line names the music, since it is a reference and not
 * part of the name it follows. With both names off it has nothing to hang from
 * and takes a small line of its own, which is the only way a booklet can print
 * the numbers alone.
 */
function headingBlocks(entry, geometry) {
    const heading = geometry.lyricSizePx * geometry.headingScale;
    const slot = slotHeadingLine(entry.slot);
    const reference = entry.reference || null;
    const referenceSize = heading * REFERENCE_SIZE_FACTOR;
    const named = entry.music || slot;

    const lines = [
        {
            content: slot,
            size: heading * TITLE_SIZE_FACTOR,
            bold: true,
            suffix: !entry.music ? reference : null,
        },
        {
            content: entry.music,
            size: heading * TITLE_SIZE_FACTOR,
            bold: true,
            suffix: reference,
        },
        {
            content: named ? null : reference,
            size: referenceSize,
        },
        {
            content: entry.variation,
            size: heading * VARIATION_SIZE_FACTOR,
            italic: true,
            fill: VARIATION_COLOR,
        },
    ].filter((line) => !!line.content);

    return lines.map((line, i) => {
        const row = textRowSvg({
            content: line.content,
            fontSize: line.size,
            fontFamily: geometry.textFont,
            width: geometry.contentWidthPx,
            bold: !!line.bold,
            italic: !!line.italic,
            fill: line.fill ?? '#000000',
            leadingScale: geometry.leadingScale ?? 1,
            suffix: line.suffix ?? null,
            suffixSize: referenceSize,
        });

        return {
            height: row.height,
            svg: row.svg,
            scale: 1,
            spaceBefore: i === 0 ? openingGapPx(entry) : 0,
            keepWithNext: true,
            startsScore: i === 0,
            breakBefore: i === 0 && !!entry.startOnNewPage,
        };
    });
}

/**
 * The slot's heading line, set in capitals.
 *
 * It names a moment of the service, not a title, and the plan pane already
 * shows it that way. Where a slot holds a single music, its name is folded onto
 * this line after " – "; that part is a title and keeps the case it was given.
 */
function slotHeadingLine(slot) {
    if (!slot) {
        return slot;
    }

    const cut = slot.indexOf(' – ');

    return cut === -1
        ? slot.toUpperCase()
        : slot.slice(0, cut).toUpperCase() + slot.slice(cut);
}

/**
 * A paragraph of instructions, flowed like everything else.
 *
 * It is set in the interface font at the booklet's lyric size, so a rubric
 * between two scores reads as the booklet talking rather than as more music. How
 * much larger or smaller than that, and how far apart its lines stand, are the
 * booklet's to say and this row's to say otherwise: see textSettings().
 *
 * A paragraph standing at the head of a slot carries the slot's name, as the
 * first score of a slot otherwise would: the words were written to introduce
 * that moment of the service, and a heading printed after them reads backwards.
 */
export function buildTextBlocks(entry, geometry, measure = null) {
    const { textSizeScale, textLineHeight } = textSettings(entry.override, geometry);
    const fontSize = geometry.lyricSizePx * TEXT_SIZE_FACTOR * textSizeScale;
    const rows = markdownRows(entry.text ?? '', {
        fontSize,
        fontFamily: geometry.textFont,
        headingScale: geometry.headingScale,
        lineHeight: textLineHeight,
        leadingScale: geometry.leadingScale ?? 1,
        layoutWidth: geometry.contentWidthPx,
        measure: measure ?? canvasMeasurer(geometry.textFont, fontSize),
    });

    const blocks = headingBlocks(entry, geometry);
    const heading = blocks.length;

    rows.forEach((row, i) => {
        blocks.push({
            height: row.height,
            svg: row.svg,
            scale: 1,
            spaceBefore: (row.spaceBefore ?? 0)
                + (i === 0 ? (heading > 0 ? titleGapPx(geometry) : openingGapPx(entry)) : 0),
            keepWithNext: !!row.keepWithNext,
            startsScore: i === 0 && heading === 0,
            breakBefore: i === 0 && heading === 0 && !!entry.startOnNewPage,
        });
    });

    return { blocks, fonts: [geometry.textFont] };
}

/**
 * A quotation set as a picture: one block, which no page turn cuts.
 *
 * As wide as it was asked to be, in the middle of the column, and in a frame of
 * the shape it was given — or, given none, as tall as the picture and the words
 * come to, but never taller than the page has room for.
 */
export async function buildQuoteBlocks(entry, geometry, measure = null) {
    const { quote } = entry;
    const fontSize = geometry.lyricSizePx * QUOTE_SIZE_FACTOR;
    const blocks = headingBlocks(entry, geometry);
    const heading = blocks.reduce((total, block) => total + block.height + block.spaceBefore, 0);
    const spaceBefore = blocks.length > 0 || entry.joinsPrevious ? titleGapPx(geometry) : mmToPx(SCORE_GAP_MM);
    const maxHeight = geometry.contentHeightPx * QUOTE_MAX_HEIGHT - heading - spaceBefore;
    const width = geometry.contentWidthPx * quote.width / 100;
    const [across, down] = quote.shape === 'auto' ? [null, null] : quote.shape.split('/').map(Number);

    let picture = null;
    let complete = true;

    try {
        picture = await quotePicture(entry.pictureUrl);
    } catch (e) {
        console.error('[booklet] could not fetch a picture', entry.pictureUrl, e);
        complete = false;
    }

    const drawn = quoteImage({
        text: entry.text,
        quote,
        picture,
        width,
        height: across === null ? null : Math.min(maxHeight, width * down / across),
        maxHeight,
        fontSize,
        measure: measure ?? quoteMeasurer(quote, fontSize, canvasMeasurer),
    });

    blocks.push({
        height: drawn.height,
        svg: centredSvg(drawn, geometry.contentWidthPx),
        scale: 1,
        spaceBefore,
        keepWithNext: false,
        startsScore: blocks.length === 0,
        breakBefore: blocks.length === 0 && !!entry.startOnNewPage,
    });

    return { blocks, fonts: [geometry.textFont, ...quoteFonts(quote)], complete };
}

/** A drawing narrower than the column, with the rest of the column shared out either side. */
function centredSvg({ svg, width, height }, columnWidth) {
    const x = -(columnWidth - width) / 2;

    return svg.replace(/viewBox="[^"]*" width="[^"]*"/, `viewBox="${x} 0 ${columnWidth} ${height}" width="${columnWidth}"`);
}

/**
 * An uploaded score: the systems RenderScoreFileJob cut out of its pages.
 *
 * An engraved PDF is kept in vector form, one SVG per page, and a system is a
 * `viewBox` window onto it — re-engraved at the booklet's size like every other
 * format. A scan has no vector form and falls back to the old behaviour: each
 * system arrives as its own image, and they are unified the only way pictures
 * can be, by scaling every one of them by the factor that takes the window they
 * were all cut to out to the width of the page.
 *
 * Either way the systems stay independent blocks, free to break across a page
 * turn, which is the whole point of cutting the pages up.
 */
export async function buildFileBlocks(entry, geometry) {
    const blocks = [];

    headingBlocks(entry, geometry).forEach((block) => blocks.push(block));

    // Fetched before anything is placed, and all at once, so the systems that
    // did arrive are laid out as though they were the whole score — a page break
    // is not lost with the system that would have carried it. A vector file's
    // page is fetched once however many systems sit on it: the cache is keyed by
    // URL, and every system of a page names the same one.
    const fetched = await Promise.all((entry.strips ?? []).map(async (strip) => {
        try {
            if (strip.pageUrl) {
                return { ...strip, pageSvg: await pageSvgText(strip.pageUrl) };
            }

            return { ...strip, dataUri: await stripDataUri(strip.url) };
        } catch (e) {
            console.error('[booklet] could not fetch a system', strip.pageUrl ?? strip.url, e);

            return null;
        }
    }));

    const drawable = fetched.filter(Boolean);
    const complete = drawable.length === fetched.length;

    stripPlacements(drawable, geometry, {
        afterHeading: blocks.length > 0,
        joinsPrevious: !!entry.joinsPrevious,
        startOnNewPage: !!entry.startOnNewPage,
        zoom: Number(fileSettings(entry.override).fileZoom),
    }).forEach((placement, i) => {
        const strip = drawable[i];

        blocks.push({
            ...placement,
            svg: strip.pageSvg !== undefined
                ? windowedPageSvg(strip, entry)
                : imageSvg(strip.dataUri, strip.width, strip.height),
        });
    });

    return { blocks, fonts: [geometry.textFont], complete };
}

/**
 * One system of a vector file: the stored page SVG, clipped to the rectangle
 * the renderer recorded for that system.
 *
 * A nested <svg> with a viewBox is what does the clipping — it maps the window
 * onto a box the system's own size, and `overflow="hidden"` keeps the rest of
 * the page out. The inner <svg> also carries the marker serializeBookletPages
 * swaps for a placeholder, so the export POST does not repeat one page's glyph
 * table once per system standing on it.
 */
export function windowedPageSvg(strip, entry) {
    const inner = scopePageIds(innerMarkupOf(strip.pageSvg), `sp${entry.fileId}_${strip.page}`);
    const w = strip.width;
    const h = strip.height;

    return `<svg xmlns="${SVG_NS}" xmlns:xlink="${XLINK_NS}" viewBox="0 0 ${w} ${h}" width="${w}" height="${h}">`
        + `<svg viewBox="${strip.rect}" width="${w}" height="${h}" overflow="hidden" preserveAspectRatio="none" `
        + `data-score-page="${entry.fileId}" data-page="${strip.page}" data-rect="${strip.rect}">`
        + `${inner}</svg></svg>`;
}

/**
 * The children of an SVG document, without its root element. Cairo writes
 * `<?xml …?><svg …>…</svg>` with nothing nested, so trimming the first tag and
 * the last is enough.
 */
export function innerMarkupOf(markup) {
    return markup
        .replace(/^[\s\S]*?<svg\b[^>]*>/i, '')
        .replace(/<\/svg>\s*$/i, '');
}

/**
 * Make a page's ids its own before it is placed beside another.
 *
 * Cairo names its glyph symbols per document — `glyph0-1`, `clip1` — so two
 * different files on one booklet page would both define `glyph0-1` and the
 * second's `<use>` would draw the first's. Prefixing every id and every
 * reference to one with a per-(file, page) tag keeps them apart; the systems of
 * one page share a tag, which is harmless because they share the page.
 */
export function scopePageIds(markup, prefix) {
    return markup
        .replace(/\bid="([^"]+)"/g, `id="${prefix}-$1"`)
        .replace(/href="#([^"]+)"/g, `href="#${prefix}-$1"`)
        .replace(/url\(#([^)]+)\)/g, `url(#${prefix}-$1)`);
}

/**
 * The gap above an entry's first line, whatever that is.
 *
 * None where the entry is joined to the one above it: an engraved staff brings
 * its own air, exactly as it does under a heading. A picture — a cut system, a
 * quote — brings none, and keeps the gap a heading would leave above it.
 */
function openingGapPx(entry) {
    return entry.joinsPrevious ? 0 : mmToPx(SCORE_GAP_MM);
}

/** The gap under a heading, which grows and shrinks with the heading itself. */
function titleGapPx(geometry) {
    return mmToPx(TITLE_GAP_MM) * (geometry.headingScale ?? 1);
}

/**
 * How tall each system stands once it is on the booklet's page, and how much of
 * a gap precedes it.
 *
 * Kept apart from the fetching so the arithmetic can be checked without a
 * browser. Nothing is glued to anything: a run of systems is exactly what should
 * be free to break across a page turn, which is the whole reason for cutting the
 * pages up in the first place.
 *
 * The zoom is the one knob an uploaded score has. It multiplies the fit-to-width
 * scale rather than replacing it, so every system of the file still shrinks by
 * the same factor and the file stays as wide as it is tall.
 *
 * @param {Array<{width: number, height: number}>} strips
 * @param {object} geometry from pageGeometry()
 * @returns {Array<{height: number, scale: number, keepWithNext: boolean}>}
 */
export function stripPlacements(strips, geometry, { afterHeading = false, joinsPrevious = false, startOnNewPage = false, zoom = 1 } = {}) {
    const window = strips.reduce((widest, strip) => Math.max(widest, strip.width || 0), 0);
    const factor = Number(zoom) > 0 ? Number(zoom) : 1;
    const scale = (window > 0 ? geometry.contentWidthPx / window : 1) * factor;

    return strips.map((strip, i) => ({
        height: (strip.height || 0) * scale,
        scale,
        keepWithNext: false,
        spaceBefore: i > 0 ? mmToPx(STRIP_GAP_MM)
            : (afterHeading || joinsPrevious ? titleGapPx(geometry) : mmToPx(SCORE_GAP_MM)),
        startsScore: i === 0 && !afterHeading,
        breakBefore: i === 0 && !afterHeading && startOnNewPage,
    }));
}

/**
 * Strips are fetched once and kept. A booklet redraws on every change, and the
 * bytes behind one of these URLs never move: the path names a rendered artifact
 * of one uploaded file, and re-uploading makes a new file rather than new bytes.
 */
const stripCache = new Map();

function stripDataUri(url) {
    if (!stripCache.has(url)) {
        stripCache.set(url, fetch(url, { credentials: 'same-origin' })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`strip request failed with ${response.status}`);
                }

                return response.blob();
            })
            .then((blob) => new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(reader.result);
                reader.onerror = () => reject(reader.error);
                reader.readAsDataURL(blob);
            }))
            .catch((e) => {
                // Not kept, so the next render tries again rather than
                // remembering a failure for as long as the page is open.
                stripCache.delete(url);

                throw e;
            }));
    }

    return stripCache.get(url);
}

/**
 * A vector file's page SVG, as text, fetched once per page. The browser
 * decompresses the `Content-Encoding: gzip` body; response.text() is the SVG.
 */
const pageSvgCache = new Map();

function pageSvgText(url) {
    if (!pageSvgCache.has(url)) {
        pageSvgCache.set(url, fetch(url, { credentials: 'same-origin' })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`page request failed with ${response.status}`);
                }

                return response.text();
            })
            .catch((e) => {
                pageSvgCache.delete(url);

                throw e;
            }));
    }

    return pageSvgCache.get(url);
}

/**
 * One system as a standalone document.
 *
 * The image is inlined rather than linked because the page has to survive the
 * trip to rsvg-convert, which has no network and no session. Both spellings of
 * the reference are written: librsvg reads the SVG2 `href`, and the xlink form
 * is what older renderers look for.
 */
function imageSvg(dataUri, width, height) {
    return `<svg xmlns="${SVG_NS}" xmlns:xlink="${XLINK_NS}" viewBox="0 0 ${width} ${height}" `
        + `width="${width}" height="${height}">`
        + `<image x="0" y="0" width="${width}" height="${height}" preserveAspectRatio="none" `
        + `href="${dataUri}" xlink:href="${dataUri}"/></svg>`;
}

/**
 * The music itself, one staff line — or one lyric row — per block.
 *
 * @returns {Promise<Array<{height: number, svg: string, spaceBefore?: number, keepWithNext?: boolean}>>}
 */
async function musicBlocks(format, entry, resolved, layoutWidthPx, geometry, host) {
    const content = arrangeSections(entry.content ?? '', format, entry.sections ?? null, { separator: '' }).source;

    if (content.trim() === '') {
        return [];
    }

    try {
        if (format === 'aretino') {
            return aretinoBlocks(content, resolved, layoutWidthPx);
        }

        if (format === 'abc') {
            return abcBlocks(content, resolved, layoutWidthPx);
        }

        if (format === 'gabc') {
            return await gabcBlocks(content, resolved, layoutWidthPx, host);
        }

        if (format === 'chordpro') {
            return await chordproBlocks(content, resolved, layoutWidthPx, geometry);
        }
    } catch (e) {
        console.error('[booklet] could not render score', entry.id, e);
    }

    return [];
}

/**
 * Aretino splits itself: splitRowSVGs is part of the renderer and returns one
 * standalone document per staff row.
 */
function aretinoBlocks(content, resolved, layoutWidthPx) {
    const svg = renderAretino(content, {
        widthMm: pxToMm(layoutWidthPx),
        zoom: 1,
        staffSpaceMm: Number(resolved.aretinoStaffSize) / 4,
        lyricSize: Number(resolved.aretinoLyricSize),
        textFont: resolved.aretinoTextFont,
        staffGap: Number(resolved.aretinoStaffGap),
        // The booklet's style says how far the lyrics stand off the music, in
        // Aretino's two names for it — without these the renderer falls through
        // to METRICS in @aretino-chant/core, and the number is a dependency's
        // rather than the table's. Worth knowing before anyone tunes them:
        // Aretino anchors on the lowest note with a staff-line floor, the mirror
        // of what ABC now does, so a chant with a low note in one line and not
        // the next wobbles between systems the way ABC used to.
        lyricDistance: Number(resolved.aretinoLyricDistance),
        lyricMinStaffDistance: Number(resolved.aretinoLyricMinStaffDistance),
        hideRepeatClef: !!resolved.aretinoHideRepeatClef,
        leftMargin: 0,
        rightMargin: 0,
        sourceMap: false,
    });

    const rows = splitRowSVGs(svg) ?? [svg];

    return rows.map((row) => ({ height: svgHeight(row), svg: row }));
}

/** Numbers the abc engravings on a page, so no two of them name a glyph alike. */
let abcSerial = 0;

/**
 * abc2svg emits one <svg> per music line, which is exactly the block the page
 * wants, and defines its shared drawings once under names of its own — `stdef`
 * for the staff lines, `f2` and the like for the faces — on the assumption that
 * every fragment it produces will end up in the same document as the defs it
 * wrote. On a booklet page they do, but so do the fragments of every other score,
 * each from an engraver of its own that wrote `stdef` too. stackSvgs keeps the
 * first of any name, and the staff-line path carries the width it was drawn at:
 * so a score laid out at a different staff scale — its width in its own units is
 * the page's divided by that scale — silently borrowed the first score's staff
 * lines and drew them short of the page, or past it.
 *
 * `%%fullsvg` is abc2svg's own answer: it appends the given suffix to every name
 * it shares and makes each fragment carry its own definitions. One suffix per
 * engraving is therefore enough to keep the scores apart, and within a score the
 * repeated definitions are identical, which is the case the first-one-wins merge
 * was written for.
 */
function abcBlocks(content, resolved, layoutWidthPx) {
    if (typeof abc2svg === 'undefined' || !abc2svg.Abc) {
        console.error('[booklet] abc2svg not loaded');

        return [];
    }

    let source = content;
    if (!/^X:/m.test(source)) {
        source = 'X:1\n' + source;
    }
    if (resolved.abcNoClef) {
        source = source.replace(/\|[|:\]]?/, '$&[K:clef=none]');
    }
    source = hungarianChordsToAbc(source);

    const pageScale = Number(resolved.abcPageScale) > 0 ? Number(resolved.abcPageScale) : 1;
    const font = safeAbcFont(resolved.abcLyricFont);
    const transpose = Number(resolved.abcTranspose) || 0;
    const lyricSkip = Number(resolved.abcLyricSkip) || 0;
    const lyricFirstSkip = Number(resolved.abcLyricFirstSkip ?? NaN);

    const preamble = `%%fullsvg a${++abcSerial}\n`
        + `%%pagewidth ${Math.round(layoutWidthPx)}px\n`
        + '%%leftmargin 0px\n%%rightmargin 0px\n%%hyphencont 0\n'
        + `%%pagescale ${pageScale}\n`
        + abcLyricFontLines(resolved, font)
        + abcChordFontLine(resolved, font)
        + `%%notespacingfactor ${resolved.abcNoteSpacing}\n`
        + '%%musicspace 0\n%%topspace 0\n'
        + `%%staffsep ${resolved.abcStaffSep}\n`
        + '%%vocalspace 0\n'
        + (Number.isFinite(lyricFirstSkip) && lyricFirstSkip >= ABC_LYRIC_FIRST_SKIP_MIN ? `%%lyricfirstskipfac ${lyricFirstSkip}\n` : '')
        + (lyricSkip >= ABC_LYRIC_SKIP_MIN ? `%%lyricskipfac ${lyricSkip}\n` : '')
        + (transpose !== 0 ? `%%transpose ${transpose}\n` : '')
        + abcHideChordsLine(resolved);

    const chunks = [];
    const abc = new abc2svg.Abc({
        img_out: (str) => chunks.push(str),
        errmsg: (msg, line) => console.warn(`[booklet] abc2svg: ${msg} (line ${line})`),
        read_file: () => null,
    });
    withAbcMeasuring(() => abc.tosvg('booklet', preamble + source));

    // Stem and staff-line widths are abc2svg's own: every chunk carries a copy
    // of the engine's stylesheet, and an inline SVG's <style> is global to the
    // page, so a per-score override here is overruled by the next score's copy
    // of `.sW`/`.slW` anyway.
    return chunks
        .filter((chunk) => chunk.trim().startsWith('<svg'))
        .map((chunk) => ({
            height: svgHeight(chunk),
            svg: chunk,
        }));
}

/**
 * exsurge draws the whole chant as one document, but marks each staff line with
 * class="chantLine", so the lines can be lifted out of it.
 */
async function gabcBlocks(content, resolved, layoutWidthPx, host) {
    if (!window.exsurge) {
        console.error('[booklet] exsurge not loaded');

        return [];
    }

    const svg = await new Promise((resolve, reject) => {
        try {
            const ctxt = new exsurge.ChantContext();
            const z = 100 / 30;
            ctxt.setFont(resolved.lyricFont, Number(resolved.lyricSize) * z * 1.3);
            ctxt.setGlyphScaling((Number(resolved.staffSize) / 100) * z / 16);
            if (Number(resolved.minLyricWordSpacing) > 0) {
                ctxt.minLyricWordSpacing = Number(resolved.minLyricWordSpacing) * z;
            }
            if (Number(resolved.hyphenWidth) > 0) {
                ctxt.hyphenWidth = Number(resolved.hyphenWidth) * z;
            }
            ctxt.condensingTolerance = Number(resolved.condensingTolerance);
            ctxt.spaceBetweenSystems = Number(resolved.spaceBetweenSystems);
            ctxt.minSpaceBelowStaff = Number(resolved.minSpaceBelowStaff);

            const mappings = exsurge.Gabc.createMappingsFromSource(ctxt, content);
            const score = new exsurge.ChantScore(ctxt, mappings, !!resolved.dropCaps);
            score.performLayoutAsync(ctxt, () => {
                score.layoutChantLines(ctxt, Math.round(layoutWidthPx), () => {
                    resolve(score.createSvg(ctxt));
                });
            });
        } catch (e) {
            reject(e);
        }
    });

    return sliceRenderedSvg(svg, '.chantLine', host);
}

async function chordproBlocks(content, resolved, layoutWidthPx, geometry) {
    // German note names are the parser's own business: `B` means B flat and `H`
    // means B natural throughout, so the chords the paragraphs carry are already
    // right, transposed or not. Only the spelling of the flat is ours to set.
    const song = await parseChordproSong(printedSource(content, 'chordpro'), {
        german: !!resolved.chordproGermanNotation,
        transpose: resolved.chordproTranspose,
        hideChords: !!resolved.chordproHideChords,
        sanitize: false,
    });

    const fontFamily = resolved.chordproFontFamily;
    const fontSize = Number(resolved.chordproFontSize);
    const paragraphs = song.bodyParagraphs ?? song.paragraphs ?? [];

    return chordproBookletBlocks(paragraphs, {
        columns: resolved.chordproColumns,
        fontSize,
        fontFamily,
        layoutWidth: layoutWidthPx,
        contentHeight: geometry.contentHeightPx,
        measure: canvasMeasurer(fontFamily, fontSize),
        spell: (chord) => displayChord(chord, resolved.chordproGermanNotation),
    });
}

/**
 * Lay one page's blocks onto a sheet of the booklet's actual paper size.
 *
 * The viewBox states the whole sheet, which is what makes the export come out as
 * real A4 or A5: SvgToPdfConverter restates a viewBox in millimetres, so a page
 * that says it is 559 x 794 units prints at 148 x 210 mm.
 */
function composePage(page, geometry, pageNumber, pageCount) {
    const fragments = [];
    const placements = [];

    page.items.forEach(({ block, y }) => {
        fragments.push(block.element ?? parseSvg(block.svg));
        placements.push({
            x: geometry.marginPx,
            y: geometry.marginPx + y,
            scale: block.scale ?? 1,
        });
    });

    if (pageCount > 1) {
        const number = textRowSvg({
            content: String(pageNumber),
            fontSize: geometry.lyricSizePx * PAGE_NUMBER_SIZE_FACTOR,
            fontFamily: geometry.textFont,
            width: geometry.contentWidthPx,
            fill: '#666666',
            leadingScale: geometry.leadingScale ?? 1,
        });

        const baselineInset = Math.max(mmToPx(PAGE_NUMBER_MIN_INSET_MM), geometry.marginPx * 0.4);

        fragments.push(parseSvg(number.svg));
        placements.push({
            x: geometry.pageWidthPx / 2,
            y: geometry.pageHeightPx - baselineInset - number.height * 0.75,
            scale: 1,
        });
    }

    const { svg } = stackSvgs(fragments, {
        placements,
        viewBox: { x: 0, y: 0, w: geometry.pageWidthPx, h: geometry.pageHeightPx },
    });

    svg.setAttribute('width', String(geometry.pageWidthPx));
    svg.setAttribute('height', String(geometry.pageHeightPx));

    // Paper, so the page is white rather than transparent wherever it is shown.
    const background = document.createElementNS(SVG_NS, 'rect');
    background.setAttribute('x', '0');
    background.setAttribute('y', '0');
    background.setAttribute('width', String(geometry.pageWidthPx));
    background.setAttribute('height', String(geometry.pageHeightPx));
    background.setAttribute('fill', '#ffffff');
    svg.insertBefore(background, svg.firstChild);
    appendEntryRegions(svg, page, geometry);

    return svg;
}

/**
 * Serialize the pages for the PDF endpoint, with the fonts embedded — rsvg has
 * no network, so a face that is not in the document is a face that is not
 * printed.
 *
 * A vector file's windowed page is replaced by a placeholder naming the file,
 * the page and the rectangle. Inlining it here would repeat one page's glyph
 * table once per system on it; the server holds the page and windows it once per
 * system instead, so the POST body carries no engraving at all for these files.
 */
export async function serializeBookletPages(pages, fonts) {
    const serializer = new XMLSerializer();
    const out = [];

    for (const page of pages) {
        const clone = page.cloneNode(true);

        clone.querySelectorAll('[data-score-page]').forEach((node) => {
            const placeholder = document.createElementNS(SVG_NS, 'g');
            placeholder.setAttribute('data-score-page', node.getAttribute('data-score-page'));
            placeholder.setAttribute('data-page', node.getAttribute('data-page'));
            placeholder.setAttribute('data-rect', node.getAttribute('data-rect'));
            node.replaceWith(placeholder);
        });

        await injectWebFontsIntoSvg(clone, fonts);
        out.push(serializer.serializeToString(clone));
    }

    return out;
}

function formatDefaults(format) {
    if (format === 'gabc') { return gabcMixin(); }
    if (format === 'abc') { return abcMixin(); }
    if (format === 'chordpro') { return chordproMixin(); }
    if (format === 'aretino') { return aretinoMixin(); }

    return {};
}

/**
 * Every family the booklet is about to be measured in, worked out before a
 * single block is built.
 *
 * The fonts a render reports are the ones it has already drawn with, which is
 * too late to be of any use: the measuring happened inside the render. So the
 * settings are resolved once up front, cheaply and without drawing anything,
 * purely to learn which faces the browser has to be holding first. See
 * ensureFontsLoaded() for what goes wrong when it is not.
 *
 * Exported for testing.
 */
export function bookletFonts(entries, geometry) {
    const fonts = new Set([geometry.textFont]);

    for (const entry of entries) {
        if (entry.kind === 'quote') { quoteFonts(entry.quote).forEach((font) => fonts.add(font)); }

        if (entry.kind !== 'score') {
            fonts.add(geometry.textFont);
            continue;
        }

        const format = entry.format;
        const resolved = resolveSettings(format, formatDefaults(format), entry.settings ?? {}, geometry, entry.override);

        fonts.add(fontOf(format, resolved, geometry));
    }

    return Array.from(fonts);
}

function fontOf(format, resolved, geometry) {
    if (format === 'gabc') { return resolved.lyricFont; }
    if (format === 'abc') { return resolved.abcLyricFont; }
    if (format === 'chordpro') { return resolved.chordproFontFamily; }
    if (format === 'aretino') { return resolved.aretinoTextFont; }

    return geometry.textFont;
}

function parseSvg(markup) {
    const doc = new DOMParser().parseFromString(markup, 'image/svg+xml');

    return doc.documentElement;
}

/**
 * How much a block must shrink to sit inside the content box.
 *
 * Never enlarges: a block narrower than the page keeps the scale it was given.
 */
function fitScale(markup, requestedScale, contentWidthPx) {
    const width = svgWidth(markup);

    if (!(width > 0)) {
        return requestedScale;
    }

    return Math.min(requestedScale, contentWidthPx / width);
}

/**
 * The width an SVG fragment declares, in its own user units.
 */
function svgWidth(markup) {
    const viewBox = markup.match(/viewBox="\s*(-?[\d.]+)[\s,]+(-?[\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)/);
    if (viewBox) {
        return parseFloat(viewBox[3]);
    }

    const width = markup.match(/\bwidth="([\d.]+)"/);

    return width ? parseFloat(width[1]) : 0;
}

function safeAbcFont(value) {
    const raw = (value ?? '').trim().replace(/['"]/g, '');
    const safe = /^[a-zA-Z0-9 .\-'&]+$/.test(raw) ? raw : 'EB Garamond';

    return /[ .\-'&]/.test(safe) ? `"${safe}"` : safe;
}
