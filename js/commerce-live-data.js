/**
 * @file
 * Loads live price and availability fragments into their placeholders.
 *
 * Product pages contain placeholders that are the same for every visitor, so
 * the pages stay cacheable. This behavior fills them for the visitor: all
 * placeholders on the page are requested together, in batches, and HTMX
 * applies each fragment as an out-of-band swap into every placeholder that
 * shows the same item. Content added later, such as the variation fields
 * Commerce swaps in when a customer picks another variation, is handled the
 * same way when behaviors attach to it.
 */
((Drupal, htmx, once) => {
  const SLOT_SELECTOR = '[data-commerce-live-data-slot]';

  /**
   * Marks placeholders as settled, showing a message where nothing arrived.
   *
   * A placeholder still holding its loading text was not answered: the
   * request failed, timed out, or the item is not viewable.
   *
   * @param {HTMLElement[]} slots
   *   The placeholders of one request.
   */
  function settle(slots) {
    slots.forEach((slot) => {
      if (slot.querySelector('[data-commerce-live-data-loading]')) {
        const message = document.createElement('span');
        message.className = 'commerce-live-data__failed';
        message.textContent = slot.dataset.commerceLiveDataFailed || '';
        slot.replaceChildren(message);
        slot.classList.add('commerce-live-data--failed');
      }
      slot.classList.remove('commerce-live-data--loading');
      slot.setAttribute('aria-busy', 'false');
    });
  }

  /**
   * Requests the fragments for a group of placeholders.
   *
   * @param {string} endpoint
   *   The fragment endpoint URL.
   * @param {string[]} tokens
   *   The fragment tokens to request.
   * @param {HTMLElement[]} slots
   *   The placeholders showing those tokens.
   */
  function request(endpoint, tokens, slots) {
    const url = new URL(endpoint, window.location.href);
    url.searchParams.set('items', tokens.join(','));
    try {
      // swap: 'none' leaves the page alone except for the out-of-band swaps
      // the response carries. HTMX reads the timeout from the source element.
      htmx
        .ajax('GET', `${url.pathname}${url.search}`, {
          source: slots[0],
          swap: 'none',
        })
        .then(
          () => settle(slots),
          () => settle(slots),
        );
    } catch (error) {
      settle(slots);
    }
  }

  /**
   * Fills live data placeholders.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Requests the fragments for the placeholders in the context.
   */
  Drupal.behaviors.commerceLiveData = {
    attach(context, settings) {
      const slots = once('commerce-live-data', SLOT_SELECTOR, context);
      if (!slots.length) {
        return;
      }
      const config = settings.commerceLiveData;
      if (!config || !config.endpoint || !htmx) {
        settle(slots);
        return;
      }
      const batchSize = Math.max(1, Number(config.batchSize) || 50);
      const slotsByToken = new Map();
      slots.forEach((slot) => {
        const token = slot.dataset.commerceLiveDataSlot;
        if (!slotsByToken.has(token)) {
          slotsByToken.set(token, []);
        }
        slotsByToken.get(token).push(slot);
      });
      // Sorted, so the same set of placeholders always asks with the same
      // URL and the endpoint's cached answer is reused.
      const tokens = Array.from(slotsByToken.keys()).sort();
      const send = () => {
        for (let start = 0; start < tokens.length; start += batchSize) {
          const batch = tokens.slice(start, start + batchSize);
          request(
            config.endpoint,
            batch,
            batch.flatMap((token) => slotsByToken.get(token)),
          );
        }
      };
      if (document.readyState === 'complete') {
        send();
        return;
      }
      // Behaviors first attach during DOMContentLoaded, before HTMX and
      // core's HTMX integration have registered their own DOMContentLoaded
      // listeners (htmx.on() waits for the DOM). A request sent now would
      // reach core's asset handling half set up and throw. Sending it as the
      // next task runs it right after every DOMContentLoaded listener.
      setTimeout(send);
    },
  };
})(Drupal, window.htmx, once);
