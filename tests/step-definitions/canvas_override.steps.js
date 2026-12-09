const { Given, Then, When } = require('@cucumber/cucumber');

// Playwright's web-first assertions provide the canonical "smart wait":
// each matcher auto-retries until it passes or the timeout elapses, so no
// sleep-then-check is ever needed.
const { expect } = require('playwright/test');

const {
  friendly,
  gotoUrl,
  waitForPageLoad,
} = require('@vardot/varbase-e2e/tests/step-definitions/varbase-e2e');

/**
 * Run a step body and rethrow any failure as a tester-friendly error.
 *
 * @param {Function} body  - async function performing the step.
 * @param {string} message - human-readable description for failures.
 */
async function attempt(body, message) {
  try {
    await body();
  } catch (err) {
    throw friendly(message, err);
  }
}

/**
 * Provision every non-admin user from worldParameters.users via Drupal's
 * /admin/people/create form. Entries flagged isAdmin: true are skipped (the
 * site-install Webmaster already exists). Idempotent.
 *
 * Example #1: Given I add testing users
 * Example #2: And I add the testing users
 */
Given(/^(?:I |we )?add( the)? testing users$/, async function (theCase) {
  const users = this.parameters.users || {};
  await attempt(async () => {
    for (const [key, info] of Object.entries(users)) {
      if (info.isAdmin) continue;
      await gotoUrl(
        this.page,
        `${this.parameters.launchUrl}/admin/people/create`,
      );
      // Fill values + tick role checkboxes via JS. Drupal CMS's Gin theme
      // wraps the password-confirm widget in an `is-initial` collapsed state
      // that hides the password inputs until an interaction event fires - a
      // normal Playwright fill() then fails actionability. Setting `.value`
      // in the page context bypasses the hidden-input check, and the form
      // posts the assigned values just the same.
      await this.page.evaluate(
        ({ data, sel }) => {
          const set = (s, val) => {
            const el = document.querySelector(s);
            if (el) el.value = val;
          };
          set(sel.name, data.username);
          set(sel.mail, data.email || `${data.username}@example.test`);
          set(sel.pass1, data.password);
          set(sel.pass2, data.password);
          for (const role of data.roles || []) {
            const cb = document.querySelector(`input[name="roles[${role}]"]`);
            if (cb) cb.checked = true;
          }
        },
        {
          data: info,
          sel: {
            name: resolveName(this, 'drupal name field'),
            mail: resolveName(this, 'drupal mail field'),
            pass1: resolveName(this, 'drupal pass1 field'),
            pass2: resolveName(this, 'drupal pass2 field'),
          },
        },
      );
      // JS-click sidesteps the Gin sticky form-actions overlay (Drupal CMS).
      await this.page.evaluate(
        (submit) => {
          const b = document.querySelector(submit);
          if (b) b.click();
        },
        resolveName(this, 'drupal form submit'),
      );
      await waitForPageLoad(this.page);
    }
  }, 'Could not provision the testing users');
});

/**
 * Toggle the Canvas Override "Enable per-content Canvas layout editing"
 * checkbox on a content type's edit form and save.
 *
 * Must be invoked while logged in as a user with both 'administer content
 * types' and 'administer canvas override'. The checkbox lives in the
 * "Canvas layout" vertical-tab fieldset on the node type form; it is present
 * in the DOM even while that tab is collapsed, so the value can be set
 * directly. The submit handler persists the third-party setting and, on
 * first enable, creates the field_canvas_layout field.
 *
 * @param {object} world   - Cucumber world (page + parameters).
 * @param {string} bundle  - The node type machine name.
 * @param {boolean} enable - TRUE to enable, FALSE to disable.
 */
async function setCanvasOverride(world, bundle, enable) {
  await gotoUrl(
    world.page,
    `${world.parameters.launchUrl}/admin/structure/types/manage/${bundle}`,
  );
  await waitForPageLoad(world.page);
  const checkboxSel = resolveName(world, 'canvas override enable checkbox');
  const checkbox = world.page.locator(checkboxSel);
  if ((await checkbox.count()) === 0) {
    throw new Error(
      'Canvas layout checkbox not found - is canvas_override installed and are you an administrator?',
    );
  }
  // Set the checkbox state directly; the node type form carries vertical-tabs
  // JS that can leave the control off-screen.
  await world.page.evaluate(
    ({ on, sel }) => {
      const cb = document.querySelector(sel);
      if (cb) cb.checked = on;
    },
    { on: enable, sel: checkboxSel },
  );
  // JS-click the submit button (sidesteps Gin's sticky form-actions overlay).
  // Browser-side validation is skipped, so a required field from another
  // module that is empty on this site cannot stop the post: the server
  // validates the form either way and reports any error.
  await world.page.evaluate(
    (submit) => {
      const form = document.querySelector('form.node-type-form');
      if (form) form.noValidate = true;
      const b =
        document.querySelector(submit) ||
        [
          ...document.querySelectorAll(
            'input[type="submit"], button[type="submit"]',
          ),
        ].find((el) => /save/i.test(el.value || el.textContent || ''));
      if (b) b.click();
    },
    resolveName(world, 'drupal form submit'),
  );
  await waitForPageLoad(world.page);
}

/**
 * Enable Canvas Override on a content type through the content type form.
 *
 * Example #1: Given I enable Canvas Override on the "page" content type
 * Example #2: And I enable Canvas Override on the "article" content type
 */
Given(
  /^I enable Canvas Override on the "([^"]*)" content type$/,
  async function (bundle) {
    await attempt(
      () => setCanvasOverride(this, bundle, true),
      `Could not enable Canvas Override on the "${bundle}" content type`,
    );
  },
);

/**
 * Disable Canvas Override on a content type through the content type form.
 *
 * Example: Given I disable Canvas Override on the "page" content type
 */
Given(
  /^I disable Canvas Override on the "([^"]*)" content type$/,
  async function (bundle) {
    await attempt(
      () => setCanvasOverride(this, bundle, false),
      `Could not disable Canvas Override on the "${bundle}" content type`,
    );
  },
);

/**
 * Create the seeded Marketing campaign node through the browser node-add form.
 *
 * The content TYPE, its fields and the default Canvas layout are provided by
 * the `tests/fixtures/marketing_campaign` recipe; this step adds the one
 * published campaign node the suite reaches at the configured path alias. It
 * is idempotent: if a campaign already lives at the alias the step does
 * nothing, so re-runs against a persistent site stay clean.
 *
 * Field values are set in the page context (like "I add testing users") so the
 * step is robust across the Olivero/Claro and Gin node forms, where CKEditor,
 * the autocomplete tags widget and the collapsed URL-alias details would
 * otherwise defeat plain actionability.
 *
 * Example #1: Given I create the Canvas Override test campaign
 * Example #2: And I create the Canvas Override test campaign
 */
Given(
  /^(?:I |we )?create the Canvas Override test campaign$/,
  async function () {
    const co = this.parameters.canvasOverride || {};
    const bundle = co.bundle || 'marketing_campaign';
    const alias = co.nodeAlias || '/canvas-override-test';
    const title = co.nodeTitle || 'Professional Web Design Services';
    await attempt(async () => {
      // Idempotency: if the alias already resolves to the campaign, skip.
      await gotoUrl(this.page, `${this.parameters.launchUrl}${alias}`);
      const heading = await this.page
        .getByRole('heading', { name: title })
        .count();
      if (heading > 0) {
        return;
      }
      await gotoUrl(
        this.page,
        `${this.parameters.launchUrl}/node/add/${bundle}`,
      );
      await waitForPageLoad(this.page);
      await this.page.evaluate(
        ({ data, sel }) => {
          const set = (s, val) => {
            const el = document.querySelector(s);
            if (el) {
              el.value = val;
              el.dispatchEvent(new Event('input', { bubbles: true }));
              el.dispatchEvent(new Event('change', { bubbles: true }));
            }
          };
          set(sel.title, data.title);
          // Free-tagging tags autocomplete - a new term is created on save.
          set(sel.tags, data.tag);
          // Body textarea (present before/under CKEditor).
          set(sel.body, data.body);
          // Drupal CMS ships pathauto with "Generate automatic URL alias"
          // checked, which ignores a manually typed alias. Uncheck it first.
          const pathauto = document.querySelector(sel.pathauto);
          if (pathauto) {
            pathauto.checked = false;
            pathauto.dispatchEvent(new Event('change', { bubbles: true }));
          }
          // URL alias lives in a collapsed details element but is in the DOM.
          set(sel.alias, data.alias);
          // Publish it. Drupal CMS puts every content type, this one included,
          // in its Basic editorial workflow, where a new item starts as a
          // Draft that only the Webmaster can see; Drupal core has no
          // moderation and a plain Published checkbox instead.
          set(sel.moderation, 'published');
          const published = document.querySelector(sel.published);
          if (published && !published.checked) {
            published.checked = true;
            published.dispatchEvent(new Event('change', { bubbles: true }));
          }
        },
        {
          data: {
            title,
            tag: co.nodeTag || 'Web Design',
            body: co.nodeBody || '',
            alias,
          },
          sel: {
            title: resolveName(this, 'node title field'),
            tags: resolveName(this, 'node tags field'),
            body: resolveName(this, 'node body field'),
            pathauto: resolveName(this, 'node path pathauto checkbox'),
            alias: resolveName(this, 'node path alias field'),
            moderation: resolveName(this, 'node moderation state select'),
            published: resolveName(this, 'node published checkbox'),
          },
        },
      );
      // JS submit sidesteps Gin's sticky form-actions overlay (Drupal CMS).
      await this.page.evaluate(
        (submit) => {
          const b = document.querySelector(submit);
          if (b) b.click();
        },
        resolveName(this, 'drupal form submit'),
      );
      await waitForPageLoad(this.page);
    }, 'Could not create the Canvas Override test campaign');
  },
);

/**
 * Resolve a varbase-e2e named selector from the world registry.
 *
 * The registry (`world.__selectorsCss`) is hydrated by varbase-e2e from
 * `cucumber.shared.js`'s `selectors.files` list - see tests/selectors/*.json
 * for the catalog. Throws when the name is unknown so a typo never silently
 * passes through to Playwright as a literal CSS string.
 */
function resolveName(world, name) {
  const css = world.__selectorsCss || {};
  const key = name.trim();
  if (Object.prototype.hasOwnProperty.call(css, key)) {
    return css[key];
  }
  const keys = Object.keys(css);
  let best = null;
  let bestDistance = Infinity;
  for (const candidate of keys) {
    const distance = (function lev(a, b) {
      const m = a.length;
      const n = b.length;
      if (!m) return n;
      if (!n) return m;
      const row = new Array(n + 1);
      for (let j = 0; j <= n; j += 1) row[j] = j;
      for (let i = 1; i <= m; i += 1) {
        let prev = i;
        for (let j = 1; j <= n; j += 1) {
          const cost = a.charCodeAt(i - 1) === b.charCodeAt(j - 1) ? 0 : 1;
          const cur = Math.min(row[j] + 1, prev + 1, row[j - 1] + cost);
          row[j - 1] = prev;
          prev = cur;
        }
        row[n] = prev;
      }
      return row[n];
    })(key, candidate);
    if (distance < bestDistance) {
      bestDistance = distance;
      best = candidate;
    }
  }
  const hint =
    best && bestDistance <= Math.max(4, Math.floor(key.length / 3))
      ? ` Did you mean "${best}"?`
      : '';
  throw new Error(
    `Unknown named selector "${key}".${hint} Run "Then print css selectors" to see all ${keys.length} registered names.`,
  );
}

/**
 * Assert a named element is present (count 1) or absent (count 0). Backs the
 * business-readable tab / link steps below so feature files read in plain
 * language instead of selector counts.
 */
async function assertPresence(world, name, present) {
  const sel = resolveName(world, name);
  const loc = world.page.locator(sel);
  await attempt(
    () => expect(loc).toHaveCount(present ? 1 : 0, { timeout: 10000 }),
    `Expected "${name}" to ${present ? 'be present' : 'be absent'}`,
  );
}

// Business-readable assertions for the Canvas Override surfaces. These let the
// access-matrix feature files read like a product spec a PMO / PO can follow,
// while reusing the same named selectors under the hood.
//
// Example #1: Then the Canvas Override tab is available
// Example #2: Then the Canvas Override tab is not available
// Example #3: Then the Reset Canvas layout tab is available
// Example #4: Then the Reset Canvas layout tab is not available
Then(/^the Canvas Override tab is available$/, async function () {
  await assertPresence(this, 'node canvas override tab', true);
});

Then(/^the Canvas Override tab is not available$/, async function () {
  await assertPresence(this, 'node canvas override tab', false);
});

Then(/^the Reset Canvas layout tab is available$/, async function () {
  await assertPresence(this, 'node canvas reset tab', true);
});

Then(/^the Reset Canvas layout tab is not available$/, async function () {
  await assertPresence(this, 'node canvas reset tab', false);
});

/**
 * Business-readable assertion that the content offers a Canvas action to
 * editors (the operation link in the content list).
 *
 * Example: Then a Canvas action is offered on the content list
 */
Then(/^a Canvas action is offered on the content list$/, async function () {
  const sel = resolveName(this, 'content canvas operation link');
  const loc = this.page.locator(sel);
  await attempt(
    () =>
      expect
        .poll(async () => loc.count(), { timeout: 10000 })
        .toBeGreaterThanOrEqual(1),
    'Expected a Canvas action on the content list',
  );
});

/**
 * Reset the Canvas layout through the HTMX flow and answer the browser's
 * native confirmation (hx-confirm). Pass "accept" to confirm the reset or
 * "dismiss"/"cancel" to keep the layout. Registers the dialog handler before
 * clicking the Reset local task, then waits for the HX-Redirect to settle.
 *
 * Example #1: When I reset the Canvas layout and accept the confirmation
 * Example #2: When I reset the Canvas layout and dismiss the confirmation
 */
When(
  /^(?:I |we )?reset the Canvas layout and (accept|dismiss|cancel) the confirmation$/,
  async function (choice) {
    const accept = choice === 'accept';
    const sel = resolveName(this, 'node canvas reset tab');
    await attempt(async () => {
      // Answer the native confirm dialog that hx-confirm raises on click.
      this.page.once('dialog', (dialog) => {
        if (accept) {
          dialog.accept().catch(() => {});
        } else {
          dialog.dismiss().catch(() => {});
        }
      });
      // The Reset tab can live in a collapsed admin-theme dropdown, so click it
      // in the page context; htmx intercepts and raises the confirm.
      await this.page.evaluate((s) => {
        const el = document.querySelector(s);
        if (el) el.click();
      }, sel);
      await waitForPageLoad(
        this.page,
        this.minWaitTime && this.minWaitTime.page,
      );
    }, `Could not reset the Canvas layout (${choice})`);
  },
);

/**
 * Assert a named selector is visible / hidden / attached / focused / enabled /
 * disabled / editable.
 *
 * Example #1: Then the "canvas override enable checkbox" element should be visible
 * Example #2: Then the "node canvas override tab" element should be attached within 5 seconds
 */
Then(
  /^the "([^"]*)" element should be (visible|hidden|attached|focused|enabled|disabled|editable)(?: within (\d+) seconds?)?$/,
  async function (name, state, sec) {
    const sel = resolveName(this, name);
    const loc = this.page.locator(sel).first();
    const timeout = sec ? Number(sec) * 1000 : 10000;
    // Delegate to Playwright's web-first (auto-retrying) assertions.
    const matchers = {
      visible: (l) => expect(l).toBeVisible({ timeout }),
      hidden: (l) => expect(l).toBeHidden({ timeout }),
      attached: (l) => expect(l).toBeAttached({ timeout }),
      focused: (l) => expect(l).toBeFocused({ timeout }),
      enabled: (l) => expect(l).toBeEnabled({ timeout }),
      disabled: (l) => expect(l).toBeDisabled({ timeout }),
      editable: (l) => expect(l).toBeEditable({ timeout }),
    };
    await attempt(
      () => matchers[state](loc),
      `Expected "${name}" (${sel}) to be ${state}`,
    );
  },
);

/**
 * Assert the count of elements matching a named selector.
 *
 * Example #1: Then the "node canvas override tab" element should have a count of 1
 * Example #2: Then the "node canvas override tab" element should have a count of 0
 */
Then(
  /^the "([^"]*)" element should have a count of (\d+)(?: within (\d+) seconds?)?$/,
  async function (name, expected, sec) {
    const sel = resolveName(this, name);
    const target = Number(expected);
    const timeout = sec ? Number(sec) * 1000 : 10000;
    // Playwright's locator engine resolves selector extensions like
    // `:has-text('X')` (used for table-row content matches); toHaveCount
    // auto-retries until the count matches or the timeout elapses.
    const loc = this.page.locator(sel);
    await attempt(
      () => expect(loc).toHaveCount(target, { timeout }),
      `Expected "${name}" (${sel}) count to be ${target}`,
    );
  },
);

/**
 * Assert the count of elements matching a named selector is at least N.
 *
 * Example: Then the "content canvas operation link" element should have a count of at least 1
 */
Then(
  /^the "([^"]*)" element should have a count of at least (\d+)(?: within (\d+) seconds?)?$/,
  async function (name, expected, sec) {
    const sel = resolveName(this, name);
    const target = Number(expected);
    const timeout = sec ? Number(sec) * 1000 : 10000;
    const loc = this.page.locator(sel);
    // expect.poll auto-retries the live count until the predicate holds.
    await attempt(
      () =>
        expect
          .poll(async () => loc.count(), { timeout })
          .toBeGreaterThanOrEqual(target),
      `Expected "${name}" (${sel}) count to be at least ${target}`,
    );
  },
);

/**
 * Assert the first element matching a named selector carries a CSS class.
 *
 * Example: Then the "canvas override enable checkbox" element should have class "form-checkbox"
 */
Then(
  /^the "([^"]*)" element should have class "([^"]*)"(?: within (\d+) seconds?)?$/,
  async function (name, cls, sec) {
    const sel = resolveName(this, name);
    const timeout = sec ? Number(sec) * 1000 : 10000;
    const loc = this.page.locator(sel).first();
    // toHaveClass with a word-boundary regex auto-retries until the class
    // is present (the element's class attribute may carry many classes).
    const escaped = cls.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    await attempt(
      () =>
        expect(loc).toHaveClass(new RegExp(`(^|\\s)${escaped}(\\s|$)`), {
          timeout,
        }),
      `Expected "${name}" (${sel}) to have class "${cls}"`,
    );
  },
);

/**
 * Assert the first element matching a named selector contains the given text.
 *
 * Example: Then the "drupal status messages" element should contain text "Canvas layout reset"
 */
Then(
  /^the "([^"]*)" element should contain text "([^"]*)"(?: within (\d+) seconds?)?$/,
  async function (name, text, sec) {
    const sel = resolveName(this, name);
    const timeout = sec ? Number(sec) * 1000 : 10000;
    const loc = this.page.locator(sel).first();
    // toContainText auto-retries until the substring appears.
    await attempt(
      () => expect(loc).toContainText(text, { timeout }),
      `Expected "${name}" (${sel}) to contain text "${text}"`,
    );
  },
);

/**
 * Click the first element matching a named selector. Falls back to a JS
 * `.click()` after a failed Playwright actionability attempt so Gin's sticky
 * form-actions overlay on Drupal CMS does not stall the click.
 *
 * Example: When I click the "node canvas override tab" element
 */
When(
  /^(?:I |we )?click(?: on)?(?: the)? "([^"]*)" element$/,
  async function (name) {
    const sel = resolveName(this, name);
    await attempt(async () => {
      const loc = this.page.locator(sel).first();
      // Wait only for attachment, not visibility: on Drupal CMS the per-content
      // Canvas tabs live inside the Gin top-bar dropdown and stay 0x0 until the
      // dropdown is expanded. A JS .click() drives them regardless of visibility.
      await loc.waitFor({ state: 'attached', timeout: 10000 });
      let clicked = false;
      if (await loc.isVisible().catch(() => false)) {
        try {
          await loc.click({ timeout: 4000 });
          clicked = true;
        } catch (e) {
          clicked = false;
        }
      }
      if (!clicked) {
        // Sticky overlays (Gin) or collapsed dropdowns: JS click bypasses
        // Playwright actionability and works on hidden-but-attached elements.
        await this.page.evaluate((s) => {
          const el = document.querySelector(s);
          if (el) el.click();
        }, sel);
      }
      // Settle is best-effort and time-boxed. Clicking a link into a heavy
      // React SPA (the Canvas editor) keeps the network busy far longer than
      // waitForPageLoad's own budget, which would blow the Cucumber step
      // timeout. Cap the settle at 8s and let the following web-first
      // assertion (which auto-retries) do the real waiting.
      const settle = waitForPageLoad(
        this.page,
        this.minWaitTime && this.minWaitTime.page,
      ).catch(() => {});
      const cap = new Promise((resolve) => {
        setTimeout(resolve, 8000);
      });
      await Promise.race([settle, cap]);
    }, `Could not click the "${name}" element`);
  },
);

/**
 * Navigate to the seeded Canvas Override article (via its path alias).
 *
 * Example: Given I am on the Canvas Override test content
 */
Given(/^I am on the Canvas Override test content$/, async function () {
  const alias =
    (this.parameters.canvasOverride &&
      this.parameters.canvasOverride.nodeAlias) ||
    '/canvas-override-test';
  await attempt(async () => {
    await gotoUrl(this.page, `${this.parameters.launchUrl}${alias}`);
    await waitForPageLoad(this.page, this.minWaitTime && this.minWaitTime.page);
  }, `Could not open the Canvas Override test content at "${alias}"`);
});

/**
 * Open the job posting from the job_posting_test_base fixture.
 *
 * Found through the content admin list rather than a path alias, because
 * Pathauto (present on Drupal CMS) may replace the alias the fixture sets.
 *
 * Example: Given I go to the job posting test content
 */
Given(/^(?:I |we )?go to the job posting test content$/, async function () {
  const search = 'Senior Drupal Developer';
  await attempt(async () => {
    await gotoUrl(
      this.page,
      `${this.parameters.launchUrl}/admin/content?type=job_posting&title=${encodeURIComponent(search)}`,
    );
    await waitForPageLoad(this.page, this.minWaitTime && this.minWaitTime.page);
    const href = await this.page.evaluate((text) => {
      const links = [...document.querySelectorAll('table tbody a[href]')];
      const hit = links.find((a) => a.textContent.includes(text));
      return hit ? hit.getAttribute('href') : null;
    }, search);
    if (!href) {
      throw new Error(
        `No job posting titled "${search}..." in the content list`,
      );
    }
    const url = href.startsWith('http')
      ? href
      : `${this.parameters.launchUrl}${href}`;
    await gotoUrl(this.page, url);
    await waitForPageLoad(this.page, this.minWaitTime && this.minWaitTime.page);
  }, 'Could not open the job posting test content');
});

/**
 * Open a content item by its exact title, found through the content list.
 *
 * Example: Given I go to the "Exposed slot new content" content
 */
Given(/^(?:I |we )?go to the "([^"]*)" content$/, async function (title) {
  await attempt(async () => {
    await gotoUrl(
      this.page,
      `${this.parameters.launchUrl}/admin/content?title=${encodeURIComponent(title)}`,
    );
    await waitForPageLoad(this.page, this.minWaitTime && this.minWaitTime.page);
    const href = await this.page.evaluate((text) => {
      const links = [...document.querySelectorAll('table tbody a[href]')];
      const hit = links.find((a) => a.textContent.trim() === text);
      return hit ? hit.getAttribute('href') : null;
    }, title);
    if (!href) {
      throw new Error(`No content titled "${title}" in the content list`);
    }
    const url = href.startsWith('http')
      ? href
      : `${this.parameters.launchUrl}${href}`;
    await gotoUrl(this.page, url);
    await waitForPageLoad(this.page, this.minWaitTime && this.minWaitTime.page);
  }, `Could not open the "${title}" content`);
});

/**
 * Read the layout the Canvas editor loaded for the node it is editing.
 *
 * Polls Canvas's own layout API (the request the editor makes) until it
 * answers, and returns every component instance in the content region,
 * nested ones included.
 *
 * @param {import('playwright').Page} page - the page showing the editor.
 *
 * @return {Promise<Array<{uuid: string, type: string}>>} The components.
 */
async function canvasEditorComponents(page) {
  await page.waitForURL(/\/canvas\/editor\/node\/\d+/, { timeout: 30000 });
  const nid = page.url().match(/\/canvas\/editor\/node\/(\d+)/)[1];
  await expect(page.getByTestId('canvas-contextual-panel')).toBeAttached({
    timeout: 30000,
  });
  return page.evaluate(async (id) => {
    const response = await fetch(`/canvas/api/v0/layout/node/${id}`, {
      credentials: 'same-origin',
    });
    if (!response.ok) {
      throw new Error(`Canvas layout API answered ${response.status}`);
    }
    const data = await response.json();
    const found = [];
    const walk = (nodes) => {
      (nodes || []).forEach((node) => {
        if (node.nodeType === 'component') {
          found.push({ uuid: node.uuid, type: node.type });
        }
        walk(node.components);
        walk(node.slots);
      });
    };
    walk(data.layout);
    return found;
  }, nid);
}

/**
 * Assert how many components the Canvas editor offers for the node.
 *
 * Example #1: Then the Canvas editor should show 0 components
 * Example #2: Then the Canvas editor should show 2 components
 */
Then(
  /^the Canvas editor should show (\d+) components?$/,
  { timeout: 60 * 1000 },
  async function (count) {
    const components = await canvasEditorComponents(this.page);
    expect(
      components,
      `The Canvas editor shows: ${JSON.stringify(components)}`,
    ).toHaveLength(Number(count));
  },
);

/**
 * Assert that the Canvas editor's preview shows (or does not show) a text.
 *
 * Example #1: Then the Canvas editor preview should show "PER-CONTENT SLOT MESSAGE"
 * Example #2: Then the Canvas editor preview should not show "SHARED TEMPLATE MESSAGE"
 */
Then(
  /^the Canvas editor preview should( not)? show "([^"]*)"$/,
  { timeout: 60 * 1000 },
  async function (negate, text) {
    const preview = this.page
      .frameLocator('iframe[title="Preview"]')
      .locator('body');
    // Wait for the preview to render the page before reading it.
    await expect(preview).toContainText(/\S/, { timeout: 30000 });
    if (negate) {
      await expect(preview).not.toContainText(text);
    } else {
      await expect(preview).toContainText(text, { timeout: 30000 });
    }
  },
);

/**
 * Add a component from the Canvas Library to the node open in the editor.
 *
 * Drags the Library item onto the empty content region, the way an editor
 * does, then waits until the editor's layout holds one more component.
 *
 * Example: When I add the "Powered by Drupal" component in the Canvas editor
 */
When(
  /^(?:I |we )?add the "([^"]*)" component in the Canvas editor$/,
  { timeout: 120 * 1000 },
  async function (label) {
    await attempt(async () => {
      const before = (await canvasEditorComponents(this.page)).length;
      await this.page
        .locator("[data-testid='canvas-side-menu'] [aria-label='Library']")
        .click();
      const item = this.page
        .locator('[aria-roledescription="draggable"]')
        .filter({ hasText: label })
        .first();
      await item.waitFor({ state: 'visible', timeout: 30000 });
      await item.scrollIntoViewIfNeeded();
      const from = await item.boundingBox();
      const frame = this.page.frameLocator('iframe[title="Preview"]');
      // An empty region shows its drop zone inside the preview; an empty
      // exposed slot shows it in the editor overlay, outside the iframe.
      const regionZone = frame
        .locator('.canvas--region-empty-placeholder, [class*=emptyDropZone]')
        .first();
      const slotZone = this.page.locator('[class*=emptySlotDropZone]').first();
      await expect
        .poll(
          async () => (await regionZone.count()) + (await slotZone.count()),
          { timeout: 30000 },
        )
        .toBeGreaterThan(0);
      const zone = (await slotZone.count()) ? slotZone : regionZone;
      const frameBox = await this.page
        .locator('iframe[title="Preview"]')
        .boundingBox();
      await zone.scrollIntoViewIfNeeded();
      const zoneBox = await zone.boundingBox();
      // Aim at the part of the drop zone inside the visible preview: a slot
      // drop zone can be wider than the preview frame, and its centre then
      // lands on the panel beside it.
      const left = zoneBox ? Math.max(zoneBox.x, frameBox.x) : 0;
      const right = zoneBox
        ? Math.min(zoneBox.x + zoneBox.width, frameBox.x + frameBox.width)
        : 0;
      const top = zoneBox ? Math.max(zoneBox.y, frameBox.y) : 0;
      const bottom = zoneBox
        ? Math.min(zoneBox.y + zoneBox.height, frameBox.y + frameBox.height)
        : 0;
      const to =
        zoneBox && right > left && bottom > top
          ? {
              x: left + Math.min((right - left) / 2, 120),
              y: top + Math.min((bottom - top) / 2, 120),
            }
          : { x: frameBox.x + frameBox.width / 2, y: frameBox.y + 400 };
      const sx = from.x + from.width / 2;
      const sy = from.y + from.height / 2;
      await this.page.mouse.move(sx, sy);
      await this.page.mouse.down();
      await this.page.mouse.move(sx + 10, sy + 8, { steps: 5 });
      await this.page.mouse.move((sx + to.x) / 2, (sy + to.y) / 2, {
        steps: 15,
      });
      await this.page.mouse.move(to.x, to.y, { steps: 20 });
      for (let i = 0; i < 6; i++) {
        // Small moves let the drop zone register the hover before release.
        // eslint-disable-next-line no-await-in-loop
        await this.page.mouse.move(to.x + (i % 2 ? 2 : -2), to.y, { steps: 2 });
      }
      await this.page.mouse.up();
      await expect
        .poll(async () => (await canvasEditorComponents(this.page)).length, {
          timeout: 30000,
        })
        .toBe(before + 1);
    }, `Could not add the "${label}" component in the Canvas editor`);
  },
);

/**
 * Resolve the seeded test content's node id, then navigate to one of its
 * Canvas Override routes (canvas | canvas/reset | canvas/default). Used by the
 * access-matrix scenarios to hit the route directly and assert a 403 / access
 * denied page for roles that must not reach it, independently of whether the
 * local-task tab is shown.
 *
 * The node id is read from `[data-history-node-id]` (present on rendered node
 * pages) so the step never has to hard-code an id.
 *
 * Example #1: Given I go to the Canvas Override test content "canvas" route
 * Example #2: Given I go to the Canvas Override test content "canvas/reset" route
 */
Given(
  /^(?:I |we )?go to the Canvas Override test content "([^"]*)" route$/,
  async function (suffix) {
    const alias =
      (this.parameters.canvasOverride &&
        this.parameters.canvasOverride.nodeAlias) ||
      '/canvas-override-test';
    await attempt(async () => {
      await gotoUrl(this.page, `${this.parameters.launchUrl}${alias}`);
      await waitForPageLoad(this.page);
      const nid = await this.page.evaluate(() => {
        const fromPath = (s) => {
          const m = s && s.match(/(?:^|\/)node\/(\d+)/);
          return m ? m[1] : null;
        };
        // drupalSettings.path.currentPath is "node/{nid}" on a node page and is
        // present for every user who can view the node, regardless of edit
        // rights or theme.
        try {
          if (
            window.drupalSettings &&
            window.drupalSettings.path &&
            window.drupalSettings.path.currentPath
          ) {
            const n = fromPath(window.drupalSettings.path.currentPath);
            if (n) return n;
          }
        } catch (e) {
          /* fall through */
        }
        // The canonical / shortlink <link> elements carry /node/{nid} in the
        // document head on every node page.
        const linkEl = document.querySelector(
          "link[rel='shortlink'], link[rel='canonical']",
        );
        if (linkEl) {
          const n = fromPath(linkEl.getAttribute('href'));
          if (n) return n;
        }
        const el = document.querySelector('[data-history-node-id]');
        if (el) return el.getAttribute('data-history-node-id');
        const m = document.body.className.match(/page-node-(\d+)/);
        if (m) return m[1];
        const link = document.querySelector("a[href*='/node/']");
        return link ? fromPath(link.getAttribute('href')) : null;
      });
      if (!nid) {
        throw new Error(
          'Could not resolve the test content node id from the page',
        );
      }
      await gotoUrl(
        this.page,
        `${this.parameters.launchUrl}/node/${nid}/${suffix}`,
      );
      await waitForPageLoad(this.page);
    }, `Could not open the Canvas Override test content "${suffix}" route`);
  },
);

/**
 * Record the status of every Canvas layout API call from here on.
 *
 * Saving a component's props in the editor goes through
 * PATCH /canvas/api/v0/layout/{entity_type}/{entity}. On a per-content layout
 * that call used to return a 500 ("A host entity is required to set entity
 * field prop sources.") for every component seeded from the content type's
 * ContentTemplate, because those carry entity-field prop sources and Canvas
 * only resolves a host entity for content templates. The editor silently
 * discarded the change, so the failure is invisible in the UI: it has to be
 * asserted on the network.
 *
 * @see https://www.drupal.org/project/canvas_override/issues/3621557
 *
 * Example: Given I watch the Canvas layout API calls
 */
Given(/^(?:I |we )?watch the Canvas layout API calls$/, function () {
  this.canvasLayoutCalls = [];
  if (this.canvasLayoutListener) {
    this.page.off('response', this.canvasLayoutListener);
  }
  this.canvasLayoutListener = (response) => {
    const url = response.url();
    if (url.includes('/canvas/api/v0/layout/')) {
      this.canvasLayoutCalls.push({
        method: response.request().method(),
        status: response.status(),
        url,
      });
    }
  };
  this.page.on('response', this.canvasLayoutListener);
});

/**
 * Assert that no watched Canvas layout API call failed.
 *
 * Example: Then no Canvas layout API call should have failed
 */
Then(
  /^no Canvas layout API call should have failed$/,
  { timeout: 60 * 1000 },
  async function () {
    const calls = this.canvasLayoutCalls || [];
    const failed = calls.filter((call) => call.status >= 400);
    expect(
      failed,
      `Canvas layout API calls failed: ${JSON.stringify(failed)}`,
    ).toHaveLength(0);
    expect(
      calls.length,
      'No Canvas layout API call was observed; the editor did not save anything.',
    ).toBeGreaterThan(0);
  },
);

/**
 * Change a setting on each of the first few components in the canvas.
 *
 * Walking several components matters: the bug this guards only fires for a
 * component whose props carry an entity-field prop source, and which component
 * that is depends on the site's ContentTemplate for the bundle (on a seeded
 * blog layout the first component is a breadcrumb block with no binding, while
 * the bound heading sits behind it). Components with no settings form, and a
 * layout with no components at all, are skipped: the accompanying assertion
 * that no Canvas layout API call failed is what guards the fix.
 *
 * Example: When I edit the first component's settings if the layout has any
 */
When(
  /^(?:I |we )?edit the first component's settings if the layout has any$/,
  { timeout: 180 * 1000 },
  async function () {
    const components = this.page.locator('[aria-label^="Draggable component"]');
    await this.page.waitForTimeout(3000);
    const total = await components.count();
    if (total === 0) {
      return;
    }

    const maxComponents = Math.min(total, 5);
    for (let index = 0; index < maxComponents; index++) {
      const box = await components.nth(index).boundingBox();
      if (!box) {
        continue;
      }
      await this.page.mouse.click(
        box.x + box.width / 2,
        box.y + Math.min(20, box.height / 2),
      );
      // Only the active tab panel (the component's Settings after the click),
      // and only selects that are shown: the Page data panel stays mounted
      // while inactive and holds hidden selects (the collapsed menu settings)
      // that cannot be operated.
      const selects = this.page.locator(
        '[role="tabpanel"][data-state="active"] select:visible',
      );
      try {
        await selects.first().waitFor({ state: 'attached', timeout: 15000 });
      } catch (e) {
        // This component exposes no settings form: move on.
        continue;
      }
      const options = await selects
        .first()
        .locator('option')
        .evaluateAll((els) => els.map((el) => el.value));
      const current = await selects.first().inputValue();
      const next = options.find(
        (value) => value !== current && value !== '_none',
      );
      if (!next) {
        continue;
      }
      await selects.first().selectOption(next);
      // Let the editor issue its layout PATCH before moving on.
      await this.page.waitForTimeout(4000);
    }
  },
);

/**
 * Set or clear "Required field" on a content type's field through Field UI.
 *
 * Example #1: When I make the "field_salary_range" field of the "job_posting" content type required
 * Example #2: When I make the "field_salary_range" field of the "job_posting" content type optional
 */
When(
  /^(?:I |we )?make the "([^"]*)" field of the "([^"]*)" content type (required|optional)$/,
  async function (field, bundle, state) {
    await attempt(async () => {
      await gotoUrl(
        this.page,
        `${this.parameters.launchUrl}/admin/structure/types/manage/${bundle}/fields/node.${bundle}.${field}`,
      );
      await waitForPageLoad(this.page);
      const checkbox = this.page.locator('input[name="required"]');
      await checkbox.setChecked(state === 'required', { force: true });
      // Gin repeats the submit button in its sticky top bar; click the first
      // visible one so the form posts with its triggering element.
      await this.page
        .locator(
          'input[type="submit"][value^="Save"], button[type="submit"]:has-text("Save")',
        )
        .filter({ visible: true })
        .first()
        .click();
      await waitForPageLoad(this.page);
      await expect(checkbox).toHaveCount(0, { timeout: 15000 });
    }, `Could not make the "${field}" field of "${bundle}" ${state}`);
  },
);

/**
 * Change the content title in the Canvas editor's page data panel.
 *
 * Example: When I change the content title in the Canvas editor to "Senior Drupal Developer (Amman, Dubai or remote)"
 */
When(
  /^(?:I |we )?change the content title in the Canvas editor to "([^"]*)"$/,
  { timeout: 90 * 1000 },
  async function (title) {
    await attempt(async () => {
      const input = this.page.locator('input[name="title[0][value]"]').first();
      await input.waitFor({ state: 'visible', timeout: 60000 });
      await input.fill(title);
      await input.press('Tab');
      // The edit is auto-saved; wait until the editor offers it for review.
      await expect(
        this.page.getByTestId('canvas-publish-review'),
      ).toContainText(/Review \d+ change/, { timeout: 30000 });
    }, `Could not change the content title in the Canvas editor to "${title}"`);
  },
);

/**
 * Create a Canvas page and move the open Canvas editor to it in the app.
 *
 * The editor is a single-page app: this changes its route the way its own
 * Pages panel does, without loading a new page from the server.
 *
 * Example: When I move inside the Canvas editor to a new Canvas page
 */
When(
  /^(?:I |we )?move inside the Canvas editor to a new Canvas page$/,
  { timeout: 90 * 1000 },
  async function () {
    await attempt(async () => {
      const id = await this.page.evaluate(async () => {
        const token = await (await fetch('/session/token')).text();
        const response = await fetch('/canvas/api/v0/content/canvas_page', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': token,
          },
          body: '{}',
        });
        if (response.status !== 201) {
          throw new Error(`Canvas page create returned ${response.status}`);
        }
        return (await response.json()).entity_id;
      });
      await this.page.evaluate((pageId) => {
        window.history.pushState(
          {},
          '',
          `/canvas/editor/canvas_page/${pageId}`,
        );
        window.dispatchEvent(new PopStateEvent('popstate'));
      }, id);
      await this.page.waitForURL(/\/canvas\/editor\/canvas_page\/\d+/, {
        timeout: 15000,
      });
    }, 'Could not move inside the Canvas editor to a new Canvas page');
  },
);

/**
 * Record every Canvas publish API call from here on.
 *
 * Example: Given I watch the Canvas publish API calls
 */
Given(/^(?:I |we )?watch the Canvas publish API calls$/, function () {
  this.canvasPublishCalls = [];
  this.page.on('response', async (response) => {
    if (response.url().includes('/canvas/api/v0/auto-saves/publish')) {
      let body = '';
      if (response.status() >= 400) {
        body = await response.text().catch(() => '');
      }
      this.canvasPublishCalls.push({ status: response.status(), body });
    }
  });
});

/**
 * Assert that publishing from the Canvas editor succeeded.
 *
 * Example: Then the Canvas publish API call should have succeeded
 */
Then(/^the Canvas publish API call should have succeeded$/, function () {
  const calls = this.canvasPublishCalls || [];
  expect(
    calls.length,
    'No Canvas publish API call was observed.',
  ).toBeGreaterThan(0);
  const failed = calls.filter((call) => call.status >= 400);
  expect(
    failed,
    `Canvas publish failed: ${JSON.stringify(failed)}`,
  ).toHaveLength(0);
});
