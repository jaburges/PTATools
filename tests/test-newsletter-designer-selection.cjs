/**
 * Exercise the same GrapesJS versions as admin/newsletter-editor.php, offline.
 * deps=$(mktemp -d)
 * npm install --prefix "$deps" --ignore-scripts jsdom@26 jquery@3 grapesjs@0.21.10 grapesjs-preset-newsletter@1.0.2
 * NODE_PATH="$deps/node_modules" node --test tests/test-newsletter-designer-selection.cjs
 */
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const { setTimeout: tick } = require('node:timers/promises');
const { JSDOM } = require('jsdom');

async function loadDesigner(t) {
    const { window } = new JSDOM(`
        <div id="gjs-editor"></div><div id="traits-container"></div>
        <div id="styles-container"></div><div id="blocks-panel"></div>
        <div id="layers-panel"></div><button id="btn-delete-section"></button>
    `, { runScripts: 'outside-only', pretendToBeVisual: true, url: 'https://example.test/' });
    t.after(() => window.close());
    window.HTMLElement.prototype.scrollIntoView = () => {};
    // jsdom fires a second load when GrapesJS writes the frame document.
    window.document.addEventListener('load', event => {
        if (event.target.tagName !== 'IFRAME') return;
        if (event.target.loaded) event.stopImmediatePropagation();
        event.target.loaded = true;
    }, true);
    window.newsletterEditorConfig = { initialHtml: '<p>Start</p>' };
    for (const pkg of ['jquery', 'grapesjs', 'grapesjs-preset-newsletter']) {
        window.eval(readFileSync(require.resolve(pkg), 'utf8'));
    }
    window.eval(readFileSync(join(__dirname, '../Azure Plugin/js/newsletter-editor.js'), 'utf8'));
    const api = window.azureNewsletterEditorApi;
    for (let i = 0; !api.getEditor() && i < 100; i++) await tick(10);
    const editor = api.getEditor();
    assert.ok(editor, 'designer initialized');
    await new Promise(resolve => editor.onReady(resolve));
    editor.Canvas.getWindow().HTMLElement.prototype.scrollIntoView = () => {};
    await tick(0);
    return { editor, api };
}

test('MCP reads the GrapesJS source and edits survive a designer save and reopen', async t => {
    const { editor, api } = await loadDesigner(t);
    const block = id => editor.BlockManager.get(id).getContent();
    editor.setComponents('<table width="600"><tr><td>' + block('section-group') + block('button')
        + '</td></tr><tr><td><a href="{{unsubscribe_url}}">Unsubscribe</a></td></tr></table>');
    await tick(50);
    editor.select(editor.getWrapper().find('p')[0]); // Designer caches old inner HTML here.
    function viaMcp(operations) {
        const input = JSON.stringify({ json: JSON.stringify(editor.getProjectData()), html: api.getEmailReadyHtml(), operations });
        return JSON.parse(execFileSync('php', [join(__dirname, 'newsletter-mcp-fixture.php')], { input }));
    }
    const saved = viaMcp([
        { name: 'nl_update_block', index: 0, args: { fields: {
            title: 'Books & Art', what_html: '<strong>Come along!</strong>', image_id: 22, alt: 'Book fair', layout_side: 'right'
        } } },
        { name: 'nl_update_block', index: 1, args: { fields: { button_label: 'Sign up', button_url: 'https://example.test/register' } } },
        { name: 'nl_add_block', args: { type: 'section', fields: {
            title: 'Next week', when: 'Friday', where: 'Gym', what_html: '<p>More books</p>', button_label: 'Help', button_url: 'https://example.test/help'
        } } },
        { name: 'nl_update_meta', args: { preheader: 'School news' } }
    ]);
    function check(html) {
        const { window } = new JSDOM(html);
        const doc = window.document;
        assert.deepEqual([...doc.querySelectorAll('h1')].map(el => el.textContent), ['Books & Art', 'Next week']);
        assert.equal(window.getComputedStyle(doc.querySelector('h1')).fontSize, '28px');
        assert.equal(doc.querySelector('.nl-stack-cols td:first-child strong').textContent, 'Come along!');
        assert.equal(doc.querySelector('.nl-stack-cols td:last-child img').alt, 'Book fair');
        assert.equal(doc.querySelector('img').src, 'https://example.test/uploads/fair.jpg');
        assert.equal(doc.querySelector('.nl-button a').href, 'https://example.test/register');
        assert.equal(doc.querySelector('.nl-button a').textContent.trim(), 'Sign up');
        assert.equal(doc.querySelector('.nl-preheader').textContent, 'School news');
        assert.equal(window.getComputedStyle(doc.querySelector('.nl-preheader')).display, 'none');
        assert.match(html, /{{unsubscribe_url}}/);
        assert.doesNotMatch(html, /nl-row-gap|nl-section-handle|Add your text content here/);
        window.close();
    }
    check(saved.html);
    editor.loadProjectData(JSON.parse(JSON.stringify(saved.project)));
    await tick(50);
    check(api.getEmailReadyHtml());
    const reopened = viaMcp([]);
    assert.deepEqual(reopened.blocks.map(b => b.block_id), saved.blocks.map(b => b.block_id));
    assert.equal(reopened.blocks[2].fields.when, 'Friday');
    assert.equal(reopened.blocks[2].fields.where, 'Gym');
    const [first, button, last] = reopened.blocks.map(b => b.block_id);
    const moved = viaMcp([
        { name: 'nl_reorder_blocks', args: { block_ids: [last, button, first] } },
        { name: 'nl_remove_block', args: { block_id: button, confirm: true } }
    ]);
    editor.loadProjectData(JSON.parse(JSON.stringify(moved.project)));
    await tick(50);
    const finalSave = viaMcp([]);
    assert.deepEqual(finalSave.blocks.map(b => b.block_id), [last, first]);
    assert.match(finalSave.html, /Next week.*Books &amp; Art/s);
    assert.doesNotMatch(finalSave.html, /Sign up/);
});

test('Newsletter designer selection', async t => {
    const { editor, api } = await loadDesigner(t);
    const block = id => editor.BlockManager.get(id).getContent();
    const find = selector => editor.getWrapper().find(selector);
    function trash() {
        const toolbar = editor.getSelected().get('toolbar');
        const remove = toolbar.find(item => item.attributes?.class === 'fa fa-trash-o');
        assert.equal(remove.attributes.title, 'Delete column');
        editor.runCommand(remove.command);
    }

    await t.test('saved table cells: keep the other column and its nested content', () => {
        editor.setComponents('<table><tr><td width="85%"><table><tr><td>Keep</td></tr></table></td>'
            + '<td width="15%">Add content here</td></tr></table>');
        editor.select(find('td')[2]);
        trash();
        assert.equal(find('td').length, 2);
        assert.equal(find('td')[0].getAttributes().width, '100%');
        assert.equal(find('td')[0].getStyle().width, '100%');
        assert.match(editor.getHtml(), /Keep/);
        assert.doesNotMatch(editor.getHtml(), /Add content here/);
    });

    await t.test('empty middle column: keep both siblings in proportion', () => {
        editor.setComponents(block('columns-3'));
        const [left, middle, right] = find('.nl-column');
        left.addAttributes({ width: '20%' });
        right.addAttributes({ width: '60%' });
        middle.components('');
        editor.select(middle);
        trash();
        assert.equal(find('.nl-column').length, 2);
        assert.equal(left.getAttributes().width, '25%');
        assert.equal(right.getAttributes().width, '75%');
        assert.match(editor.getHtml(), /Column 1.*Column 3/s);
        editor.select(find('.nl-stack-cols')[0]);
        editor.runCommand('pta-delete-section');
        assert.equal(find('.nl-stack-cols').length, 0);
    });

    await t.test('deleting a selected image column keeps the other column until it too is deleted', () => {
        editor.setComponents(block('columns-2'));
        const [left, right] = find('.nl-column');
        right.components('<img alt="Picture" src="picture.png">');
        editor.select(right);
        trash();
        assert.equal(find('.nl-column').length, 1);
        assert.equal(left.getAttributes().width, '100%');
        assert.match(editor.getHtml(), /Left column/);
        editor.select(left);
        editor.runCommand('core:component-delete');
        assert.equal(find('.nl-stack-cols').length, 0);
    });

    const size = editor.StyleManager.getSectors().at(0).getProperties()
        .find(prop => prop.get('property') === 'font-size');

    await t.test('a Heading block inside a column targets its heading, not the column', () => {
        editor.setComponents(block('columns-2'));
        const column = find('.nl-column')[0];
        column.append(block('heading'));
        const headingTable = column.find('table').at(-1);
        editor.select(headingTable);
        assert.equal(size.getValue(), '28px');
        size.upValue('32px');
        editor.select(column.find('h1')[0]);
        assert.equal(size.getValue(), '32px');
    });

    await t.test('heading and its wrapper edit the heading size, including after reload', async () => {
        editor.setComponents(block('heading') + block('text-block'));
        const heading = find('h1')[0];
        editor.select(heading);
        assert.equal(size.getValue(), '28px');
        size.upValue('36px');
        editor.select(heading.parent());
        assert.equal(size.getValue(), '36px');
        size.upValue('18px');
        const saved = JSON.stringify(editor.getProjectData());
        editor.loadProjectData(JSON.parse(saved));
        await tick(0);
        const email = new JSDOM(api.getEmailReadyHtml()).window;
        assert.equal(email.document.querySelectorAll('h1').length, 1);
        assert.equal(email.getComputedStyle(email.document.querySelector('h1')).fontSize, '18px');
        assert.equal(email.getComputedStyle(email.document.querySelector('p').parentElement).fontSize, '14px');
        email.close();
    });
});
