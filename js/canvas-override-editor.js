/**
 * @file
 * Hides the Canvas editor's Page data tab label on Canvas Override nodes.
 *
 * Only the tab label is hidden. When a component is selected, the editor moves
 * to that component's Settings tab. When none is selected, Page data is the
 * only panel and its form stays visible: it holds the title, the publishing
 * information and the menu settings, the only node data edited in Canvas. Canvas Override removes every other entity field from that form on
 * the server, since field data is edited on the standard Drupal edit form.
 *
 * Drupal Canvas ships its editor as a prebuilt bundle, so this runs alongside
 * that bundle instead of being compiled into it.
 */

((Drupal, drupalSettings, once) => {
  'use strict';

  const TRIGGER = '[data-testid="canvas-contextual-panel--page-data"]';
  const HIDDEN_CLASS = 'canvas-override-hidden';

  /**
   * Whether the Page data tab label should be hidden for this request.
   *
   * @return {boolean}
   *   TRUE when the editor is showing a Canvas Override enabled node.
   */
  function shouldHide() {
    return (
      drupalSettings.canvas !== undefined &&
      drupalSettings.canvas.hidePageDataPanel === true
    );
  }

  /**
   * Hides the Page data tab label and moves to the next tab when there is one.
   */
  function hidePageData() {
    document.querySelectorAll(TRIGGER).forEach((trigger) => {
      trigger.classList.add(HIDDEN_CLASS);
      trigger.setAttribute('hidden', 'hidden');

      // The editor mounts with Page data selected. Move to the next available
      // tab (a selected component's Settings) when there is one; with no
      // component selected Page data is the only panel and stays shown.
      if (trigger.getAttribute('data-state') !== 'active') {
        return;
      }
      const list = trigger.closest('[role="tablist"]');
      const next = list
        ? [...list.querySelectorAll('[role="tab"]')].find(
            (tab) => tab !== trigger && !tab.hasAttribute('hidden'),
          )
        : null;
      if (next) {
        next.click();
      }
    });
  }

  Drupal.behaviors.canvasOverrideEditor = {
    attach(context) {
      if (!shouldHide()) {
        return;
      }

      // The editor renders after this behaviour runs and re-renders as the
      // user works, so watch for the tab reappearing rather than running once.
      once('canvas-override-editor', 'body', context).forEach((body) => {
        hidePageData();
        new MutationObserver(hidePageData).observe(body, {
          childList: true,
          subtree: true,
        });
      });
    },
  };
})(Drupal, drupalSettings, once);
