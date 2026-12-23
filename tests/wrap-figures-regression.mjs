/**
 * Regression for the inline image+caption markup used by older manual imports:
 *
 *   <p><img src="…">图3-4</p>
 *
 * wrapFigures() used to treat that paragraph as caption-only, look at sibling
 * nodes for the image, and then remove the paragraph (with its own image).
 * With four consecutive paragraphs 3-4/3-5/3-6 were removed and 3-7 lost its
 * caption.  Run this with jsdom to make sure every image survives and keeps
 * its own caption.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const template = fs.readFileSync(path.join(root, 'templates', 'single-manual.php'), 'utf8');

const blocks = [...template.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)].map((m) => m[1]);
const script = blocks.find((block) => block.includes('function wrapFigures()'));
assert.ok(script, 'wrapFigures() script block should exist in templates/single-manual.php');
assert.ok(!script.includes('<?php'), 'wrapFigures() must stay plain JS for this regression harness');

function render(contentHtml) {
    const dom = new JSDOM(
        `<!doctype html><html><body><div class="lisun-manual-content">${contentHtml}</div></body></html>`,
        { runScripts: 'outside-only' }
    );
    dom.window.eval(script);
    return dom.window.document.querySelector('.lisun-manual-content');
}

function figures(content) {
    return [...content.querySelectorAll('figure')].map((figure) => ({
        src: figure.querySelector('img')?.getAttribute('src') ?? null,
        caption: figure.querySelector('figcaption')?.textContent.trim() ?? null,
        directChild: figure.parentElement?.classList.contains('lisun-manual-content') ?? false,
    }));
}

// The exact shape that caused the production loss: four image+caption pairs in
// the same <p>, separated by the real headings and explanatory paragraphs.
const inline = `
<h3>3.3 辅助仪器接线</h3>
<h4>3.3.1 VFTC-CAL接线</h4>
<p>瞬态脉冲校准组件VFTC-CAL接线，见图3-4。</p>
<p><img src="https://example.test/figure-3-4.jpg" width="1037" height="619">图3-4</p>
<h4>3.3.2 BNC转接头接线</h4>
<p>NBC转接头和瞬态脉冲校准组件VFTC-CAL配合使用，见图3-5。</p>
<p><img src="https://example.test/figure-3-5.jpg" width="966" height="603">图3-5</p>
<h4>3.3.3 LIS-CAR接线</h4>
<p>校准电阻LIS-CAR接线，见图3-6、图3-7。</p>
<p><img src="https://example.test/figure-3-6.jpg" width="1091" height="606">图3-6</p>
<p><img src="https://example.test/figure-3-7.jpg" width="1145" height="586">图3-7</p>
<p>注：校准电阻应放置于金属参考接地板上。</p>
`;
const content = render(inline);

assert.equal(content.querySelectorAll('img').length, 4, 'all four inline images must survive wrapFigures()');
assert.deepEqual(figures(content), [
    { src: 'https://example.test/figure-3-4.jpg', caption: '图3-4', directChild: true },
    { src: 'https://example.test/figure-3-5.jpg', caption: '图3-5', directChild: true },
    { src: 'https://example.test/figure-3-6.jpg', caption: '图3-6', directChild: true },
    { src: 'https://example.test/figure-3-7.jpg', caption: '图3-7', directChild: true },
], 'each image must keep its own caption and its <figure> must be moved out of the old <p>');

// A caption in its own paragraph must still attach to the adjacent figure.
const separate = render('<p>说明文字</p><figure><img src="https://example.test/figure-4-1.jpg"></figure><p>图4-1</p>');
assert.equal(separate.querySelectorAll('img').length, 1);
assert.equal(separate.querySelector('figure')?.classList.contains('lisun-manual-figure'), true);
assert.deepEqual(figures(separate), [
    { src: 'https://example.test/figure-4-1.jpg', caption: '图4-1', directChild: true },
]);

// An already standard figure/caption pair must be left intact.
const standard = render('<figure><img src="https://example.test/figure-3-1.jpg"><figcaption class="manual-caption">图3-1</figcaption></figure>');
assert.deepEqual(figures(standard), [
    { src: 'https://example.test/figure-3-1.jpg', caption: '图3-1', directChild: true },
]);

console.log('wrap-figures-regression: OK (4/4 inline images, captions intact)');
