import assert from 'node:assert/strict';
import test from 'node:test';

import { cropOf, quoteImage, quoteMeasurer } from '../../resources/js/quote-image.js';

// The upload half registers itself with Alpine as it loads.
globalThis.window ??= {};
globalThis.document ??= { addEventListener() {} };

const { shrunkSize } = await import('../../resources/js/quote-picture.js');

/** Half an em a letter: wide enough to wrap, simple enough to count. */
const measure = (text, { fontSize = 80 } = {}) => text.length * fontSize * 0.5;

const QUOTE = {
    citation: '', layout: 'over', position: 'auto', align: 'center', font: 'Merriweather', scale: 1, bold: false,
    italic: false, ink: 'auto', shade: 62, fit: 'cover', focusX: 50, focusY: 50, shape: 'auto', width: 100,
};

const PICTURE = { dataUri: 'data:image/jpeg;base64,AAAA', width: 1000, height: 500 };

const draw = (options = {}, quote = {}) => quoteImage({
    text: 'Én vagyok a világ világossága.', picture: null, width: 1920, height: 1080, fontSize: 80, ground: '#000000', measure,
    ...options, quote: { ...QUOTE, ...quote },
});

const texts = (svg) => [...svg.matchAll(/<text x="([^"]*)" y="([^"]*)"[^>]*font-size="([^"]*)" fill="([^"]*)"[^>]*>([^<]*)</g)]
    .map(([, x, y, size, fill, content]) => ({ x: Number(x), y: Number(y), size: Number(size), fill, content }));

test('words alone are white on a decks black and black on paper', () => {
    assert.equal(texts(draw().svg)[0].fill, '#ffffff');
    assert.equal(texts(draw({ ground: null, height: null }).svg)[0].fill, '#000000');
});

test('words over a picture are white on paper too', () => {
    const [shadow, words] = texts(draw({ ground: null, height: null, picture: PICTURE }).svg);

    assert.equal(words.fill, '#ffffff');
    assert.equal(shadow.fill, '#000000');
    assert.equal(shadow.content, words.content);
    assert.ok(shadow.x > words.x && shadow.y > words.y);
});

test('words stand at the foot of a picture, and in the middle without one', () => {
    const over = texts(draw({ picture: PICTURE }).svg);
    const alone = texts(draw().svg);

    assert.ok(over.every((line) => line.y > 1080 * 0.85 && line.y < 1080));
    assert.ok(alone.every((line) => Math.abs(line.y - 540) < 80));
});

test('words over a picture are sized by its frame, whatever size the text around it is', () => {
    const size = (options) => texts(draw({ picture: PICTURE, text: 'Szeress!', ...options }).svg)[0].size;

    assert.equal(size({ fontSize: 80 }), size({ fontSize: 12 }));
    assert.ok(Math.abs(size({ width: 960, height: 540 }) * 2 - size()) < 0.01);
});

test('a longer quote keeps to the lower half of the picture until it would be too small to read', () => {
    const highest = (text) => Math.min(...texts(draw({ picture: PICTURE, text }).svg).map((line) => line.y));
    const huge = draw({ picture: PICTURE, text: 'hosszú szavak '.repeat(200) });

    assert.ok(highest('hosszú szavak '.repeat(35)) > 540);
    assert.equal(huge.overflows, false);
    assert.ok(Math.min(...texts(huge.svg).map((line) => line.y)) < 540);
});

test('the source is measured in its own face', () => {
    const measured = quoteMeasurer(QUOTE, 10, (font) => () => font);

    assert.equal(measured('a'), "'Merriweather'");
    assert.equal(measured('a', { fontFamily: "'Inter'" }), "'Inter'");
});

test('a quote breaks where its author broke it', () => {
    const lines = texts(draw({ text: 'egy\nkettő' }).svg);

    assert.deepEqual(lines.map((line) => line.content), ['egy', 'kettő']);
    assert.ok(lines[1].y > lines[0].y);
});

test('a quote too long for its frame is set smaller rather than cut', () => {
    const drawn = draw({ text: 'hosszú szavak '.repeat(80) });
    const lines = texts(drawn.svg);

    assert.equal(drawn.overflows, false);
    assert.ok(lines[0].size < 80);
    assert.ok(Math.max(...lines.map((line) => line.y)) < 1080);
});

test('a quote nothing can save says that it overflows', () => {
    assert.equal(draw({ text: 'hosszú szavak '.repeat(3000) }).overflows, true);
});

test('the source stands under the words and smaller', () => {
    const [words, source] = texts(draw({ text: 'Szeress!' }, { citation: 'Jn 8,12' }).svg);

    assert.equal(source.content, 'Jn 8,12');
    assert.ok(source.size < words.size);
    assert.ok(source.y > words.y);
});

test('the source keeps as close to the words as their lines keep to each other', () => {
    const CAP_HEIGHT = 0.7;

    for (const picture of [null, PICTURE]) {
        const [first, last, source] = texts(draw({ text: 'Szeress!\nÉs tégy, amit akarsz.', picture }, { citation: 'Ágoston' }).svg)
            .filter((line) => line.fill === '#ffffff');

        // What the eye sees is the air from one baseline to the tops of the capitals below it.
        const air = (above, below) => below.y - below.size * CAP_HEIGHT - above.y;

        assert.equal(source.content, 'Ágoston');
        assert.ok(air(last, source) <= air(first, last) * 1.1, `${air(last, source)} > ${air(first, last)}`);
    }
});

test('a picture without words is shown as it is, undarkened', () => {
    const { svg } = draw({ text: '', picture: PICTURE });

    assert.match(svg, /<image /);
    assert.doesNotMatch(svg, /fill-opacity/);
});

test('a frame of no fixed height is as tall as its picture, but never taller than it may be', () => {
    const open = { ground: null, height: null, width: 400, fontSize: 12, picture: PICTURE };

    assert.equal(draw(open).height, 200);
    assert.equal(draw({ ...open, maxHeight: 150 }).height, 150);
});

test('words beside a picture keep off it, whichever side it stands on', () => {
    const left = texts(draw({ picture: PICTURE }, { layout: 'left', align: 'left' }).svg);
    const right = texts(draw({ picture: PICTURE }, { layout: 'right', align: 'left' }).svg);

    assert.ok(left.every((line) => line.x > 1920 * 0.46));
    assert.ok(right.every((line) => line.x + line.content.length * line.size * 0.5 < 1920 * 0.54));
});

test('words beneath a picture start below it', () => {
    const { svg } = draw({ picture: PICTURE }, { layout: 'above' });
    const foot = Number(svg.match(/<svg x="0" y="0" width="1920" height="([^"]*)"/)[1]);

    assert.ok(foot >= 1080 * 0.35);
    assert.ok(texts(svg).every((line) => line.y > foot));
});

test('a cropped picture keeps the part it was told to', () => {
    const box = { width: 500, height: 500 };

    assert.deepEqual(cropOf(PICTURE, box, { focusX: 0, focusY: 50 }), { x: 0, y: 0, width: 500, height: 500 });
    assert.equal(cropOf(PICTURE, box, { focusX: 100, focusY: 50 }).x, 500);
});

test('markup in a quote is words, not markup', () => {
    assert.match(draw({ text: 'a <script> & b' }).svg, /&lt;script&gt; &amp;/);
});

test('a photo is brought down to the projectors size and a small one left alone', () => {
    assert.deepEqual(shrunkSize({ width: 4000, height: 3000 }), { width: 1920, height: 1440 });
    assert.deepEqual(shrunkSize({ width: 800, height: 600 }), { width: 800, height: 600 });
});
