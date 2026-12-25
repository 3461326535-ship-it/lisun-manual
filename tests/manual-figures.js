// Run with Node and jsdom 26 available on NODE_PATH.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { JSDOM } = require('jsdom');
const read = file => fs.readFileSync(__dirname + '/../' + file, 'utf8');
const pdf = read('includes/class-pdf-download.php');
const languages = pdf.match(/const TRANSLATION_LANGS = '([^']+)'/)[1];
const template = read('templates/single-manual.php').replace('<?php echo esc_js(Lisun_Manual_Pdf_Download::TRANSLATION_LANGS); ?>', languages);
const script = read('assets/js/manual-figures.js');
const start = template.indexOf('var endpoint = new URL(');
const end = template.indexOf('fetch(endpoint.href', start);
assert.ok(start >= 0 && end > start);
const download = new Function('window', template.slice(start, end) + 'return endpoint;');
for (const host of ['www', 'demo1', 'web1', 'vi', 'zh-tw']) {
    const url = download({ location: { href: 'https://' + host + '.lisungroup.com/?post_type=manual&p=123&preview=true&lisun_pdf_token=old#section' } });
    assert.equal(url.searchParams.get('post_type'), 'manual');
    assert.equal(url.searchParams.get('p'), '123');
    assert.equal(url.searchParams.get('preview'), 'true');
    assert.equal(url.searchParams.get('lisun_pdf'), '1');
    assert.equal(url.searchParams.has('lisun_pdf_token'), false);
    assert.equal(url.searchParams.has('lisun_pdf_json'), ['vi', 'zh-tw'].includes(host));
    assert.equal(url.hash, '');
}
function render(body) {
    const dom = new JSDOM('<main class="lisun-manual-content">' + body + '</main>');
    new Function('document', script)(dom.window.document);
    return dom.window.document.querySelector('main');
}
for (const label of ['Figure 1', '图 1', 'Hình 1']) {
    const el = render('<p><img id="a"><a href="/b"><picture><img id="b"></picture></a><img id="c">' + label + '</p>');
    assert.deepEqual([...el.querySelectorAll('figure img')].map(i => i.id), ['a','b','c']);
    assert.ok(el.querySelector('a picture #b'));
    assert.equal(el.querySelectorAll('figure').length, 1);
    assert.equal(el.querySelector('figcaption').textContent, label);
}
const single = render('<p><img id="big">Figure 2</p><p>Warning <img data-lisun-mode="inline"></p>');
assert.ok(single.querySelector('figure > #big + figcaption'));
assert.ok(single.querySelector('p > img.lisun-inline-icon'));
assert.equal(single.querySelectorAll('figure').length, 1);
console.log('PASS download URLs, shared captions, single figures and inline icons');
