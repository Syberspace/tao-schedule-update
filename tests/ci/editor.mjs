import { chromium } from 'playwright-core';
import { appendFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const [, , editor, id] = process.argv;
const browser = await chromium.launch({ channel: 'chrome' });
const page = await browser.newPage({ baseURL: 'http://127.0.0.1:8080' });
page.setDefaultTimeout(20000);
page.on('pageerror', error => console.error(error.message));
const date = page.locator('#tao_sc_publish_pubdate_display');
const hidden = page.locator('#tao_sc_publish_pubdate');
const edit = '/wp-admin/post.php?post=' + id + '&action=edit';
async function loadBlockEditor() {
  await page.goto(edit, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.getCurrentPostId());
  await page.keyboard.press('Escape');
  await page.locator('.editor-sidebar').getByText('Scheduled Update', { exact: true }).waitFor();
  assert.equal(await date.count(), 0);
}

async function checkPost(status, when) {
  await page.waitForFunction(([expected, date]) => {
    const store = wp.data.select('core/editor');
    const post = store.getCurrentPost();
    return !store.isSavingPost() && post.status === expected && post.date === date;
  }, [status, when]);
}

async function gutenberg() {
  const next = new Date();
  next.setUTCMonth(next.getUTCMonth() + 1, 15);
  const day = next.toISOString().slice(0, 10);
  const first = day + 'T09:30:00';
  const last = day + 'T14:25:00';
  await loadBlockEditor();
  await checkPost('draft', null);
  await page.evaluate(date => {
    wp.data.dispatch('core/editor').editPost({ title: 'Edited in Gutenberg', date });
  }, first);
  const schedule = page.getByRole('button', { name: 'Schedule', exact: true });
  await schedule.first().click();
  await page.locator('.editor-post-publish-panel').getByRole('button', { name: 'Schedule', exact: true }).click();
  await checkPost('future', first);
  await reportCoverage();
  await page.evaluate(async () => {
    const post = wp.data.select('core/editor').getCurrentPost();
    await wp.apiFetch({
      path: '/wp/v2/posts/' + post.id + '/autosaves',
      method: 'POST',
      data: { title: 'Autosaved revision', content: 'Unconfirmed edit' },
    });
  });
  await loadBlockEditor();
  await checkPost('future', first);

  async function save(changes) {
    await page.evaluate(async edits => {
      const actions = wp.data.dispatch('core/editor');
      actions.editPost(edits);
      await actions.savePost();
    }, changes);
  }
  await save({ date: last });
  await checkPost('future', last);
  await save({ status: 'draft', date: null });
  await checkPost('draft', null);
  await loadBlockEditor();
  await checkPost('draft', null);
  await save({ date: last, status: 'future' });
  await checkPost('future', last);
}

async function classic() {
  await page.goto(edit, { waitUntil: 'domcontentloaded' });
  await page.locator('#preview-action').waitFor({ state: 'visible' });
  assert.equal(await page.locator('#submitpost .misc-pub-curtime').isVisible(), false);
  await page.locator('#post #title').fill('Edited in classic');
  await page.locator('#tao_sc_publish_pubdate_display.hasDatepicker').waitFor({ state: 'attached' });
  // Open the metabox if WordPress collapsed it by default.
  if (!await date.isVisible()) {
    await page.locator('#meta_tao_sc_publish .handlediv').click();
  }
  // Simulate an existing schedule that became overdue while editing.
  await hidden.evaluate(input => {
    input.value = '01.01.2000';
    input.dispatchEvent(new Event('change', { bubbles: true }));
  });
  assert.equal(await page.locator('#pastmsg').isVisible(), true);
  await page.locator('#tao-clear-date').click();
  assert.equal(await hidden.inputValue(), '');
  assert.equal(await date.inputValue(), '');
  assert.equal(await page.locator('#pastmsg').isVisible(), false);
  await date.click();
  await page.locator('#ui-datepicker-div .ui-datepicker-next').click();
  await page.locator('#ui-datepicker-div a[data-date="15"]').click();
  const selected = await hidden.inputValue();
  assert.match(selected, /^15[.]\d{2}[.]\d{4}$/);
  await page.selectOption('#tao_sc_publish_pubdate_time', '14');
  await page.selectOption('[name=tao_sc_publish_pubdate_time_mins]', '25');
  await reportCoverage();
  await Promise.all([page.waitForNavigation(), page.click('#publish')]);
  await page.goto(edit, { waitUntil: 'domcontentloaded' });
  assert.equal(await hidden.inputValue(), selected);
}

async function reportCoverage() {
  const file = editor === 'classic' ? '/js/publish-datepicker.js' : '/js/block-editor.js';
  const scripts = await page.coverage.stopJSCoverage();
  const asset = scripts.find(script => script.url.split('?')[0].endsWith(file));
  assert.ok(asset, 'Missing editor script coverage');
  const functions = asset.functions.filter(fn => fn.ranges[0].startOffset !== 0);
  const executed = functions.filter(fn => fn.ranges[0].count > 0);
  const result = 'Editor script function coverage (' + editor + ') ' + executed.length + '/' + functions.length;
  console.log(result);
  if (process.env.GITHUB_STEP_SUMMARY) {
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, result + '\n');
  }
}

try {
  await page.goto('/wp-login.php');
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', process.env.TAO_ADMIN_PASSWORD);
  await page.click('#wp-submit');
  await page.waitForURL('**/wp-admin/**');
  await page.coverage.startJSCoverage();
  await (editor === 'classic' ? classic() : gutenberg());
  console.log('PASS schedule persisted in', editor);
} catch (error) {
  console.error(page.url().split('?')[0], await page.title());
  throw error;
} finally {
  await browser.close();
}
