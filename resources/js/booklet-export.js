import { serializeBookletPages } from './booklet-render.js';

/**
 * The pages the browser engraved, on their way to the printer.
 *
 * The one road out of both places a booklet can be downloaded from: the editor
 * and the shared link. They differ in the address they post to and in nothing
 * else.
 *
 * The imposition is named rather than performed here: the pages go up in reading
 * order at their own size whichever item was chosen, and the server nests them
 * onto sheets, where the paper sizes already live. So the three downloads differ
 * by one word in the request body, and the booklet is engraved once however it
 * is printed.
 *
 * @param {object} booklet
 * @param {SVGElement[]} booklet.pages
 * @param {string[]} booklet.fonts
 * @param {string} booklet.imposition one of BookletImposition's values
 * @param {string} booklet.url
 * @param {string} booklet.csrfToken
 * @param {string} booklet.title
 * @param {string} booklet.pageSize
 */
export async function downloadBookletPdf({ pages, fonts, imposition, url, csrfToken, title, pageSize }) {
    const svgs = await serializeBookletPages(pages, fonts);

    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
            Accept: 'application/pdf',
        },
        body: JSON.stringify({ pages: svgs, imposition }),
    });

    // A refusal can arrive as a redirect to a page that loads perfectly well,
    // so an answer that is not a PDF is a failure whatever its status says.
    if (!response.ok || !(response.headers.get('Content-Type') ?? '').includes('application/pdf')) {
        throw new Error(`export failed with ${response.status}`);
    }

    const objectUrl = URL.createObjectURL(await response.blob());
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = bookletFilename(title, pageSize, imposition);
    link.click();
    URL.revokeObjectURL(objectUrl);
}

/** What the file is called: the booklet, its paper, and how it was imposed. */
export function bookletFilename(title, pageSize, imposition) {
    return (title || 'fuzet')
        + (pageSize ? '.' + pageSize : '')
        + (imposition === 'full' ? '' : '.' + imposition.replace('_', '-'))
        + '.cantores.hu.pdf';
}
