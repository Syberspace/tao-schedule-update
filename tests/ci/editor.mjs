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
try {
  await page.goto('/wp-login.php');
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', process.env.TAO_ADMIN_PASSWORD);
  await page.click('#wp-submit');
  await page.waitForURL('**/wp-admin/**');
  await page.coverage.startJSCoverage();
  await page.goto(edit, { waitUntil: 'domcontentloaded' });
  if (editor === 'gutenberg') {
    await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.getCurrentPostId());
    await page.keyboard.press('Escape');
    const status = page.locator(
      '.editor-post-status__toggle, .editor-post-status.is-read-only, .dataforms-layouts-panel__field-control'
    ).filter({ hasText: /^Scheduled Update$/ });
    await status.waitFor({ state: 'visible' });
    assert.equal(await page.evaluate(() => wp.data.select('core/editor').getEditedPostAttribute('status')), 'tao_sc_publish');
  } else {
    await page.locator('#preview-action').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#submitpost .misc-pub-curtime').isVisible(), false);
    await page.locator('#post #title').fill('Edited in classic');
  }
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
  const scripts = await page.coverage.stopJSCoverage();
  const picker = scripts.find(script => script.url.split('?')[0].endsWith('/js/publish-datepicker.js'));
  assert.ok(picker, 'Missing date picker coverage');
  const functions = picker.functions.filter(fn => fn.ranges[0].startOffset !== 0);
  const executed = functions.filter(fn => fn.ranges[0].count > 0);
  const result = 'Date picker function coverage (' + editor + ') ' + executed.length + '/' + functions.length;
  console.log(result);
  if (process.env.GITHUB_STEP_SUMMARY) {
    appendFileSync(process.env.GITHUB_STEP_SUMMARY, result + '\n');
  }
  if (editor === 'classic') {
    await Promise.all([page.waitForNavigation(), page.click('#publish')]);
  } else {
    const saved = page.waitForResponse(response =>
      response.request().method() === 'POST' && response.url().includes('meta-box-loader'));
    await page.evaluate(async () => {
      const actions = wp.data.dispatch('core/editor');
      actions.editPost({ title: 'Edited in Gutenberg' });
      await actions.savePost();
    });
    // post.php redirects after edit_post(). Check persistence after the redirect.
    const response = await saved;
    assert.ok(response.ok() || response.status() === 302,
      'Unexpected meta box response ' + response.status());
  }
  await page.goto(edit, { waitUntil: 'domcontentloaded' });
  assert.equal(await hidden.inputValue(), selected);
  console.log('PASS schedule persisted in', editor);
} catch (error) {
  console.error(page.url().split('?')[0], await page.title());
  throw error;
} finally {
  await browser.close();
}
