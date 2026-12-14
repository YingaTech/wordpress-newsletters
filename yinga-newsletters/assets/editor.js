// In the block editor both blocks are placeholders: their content comes from the Newsletters screens.
(function (blocks, el, i18n) {
  var __ = i18n.__;
  function box(text, sub) {
    return el.createElement('div', { style: { border: '1px dashed #8c8f94', borderRadius: '8px', padding: '20px', background: '#f6f7f7' } },
      el.createElement('strong', null, text), el.createElement('p', { style: { margin: '6px 0 0' } }, sub));
  }
  blocks.registerBlockType('yinga/newsletter', {
    edit: function () { return box(__('Newsletter', 'yinga-newsletters'), __('The newsletter, its downloads and the earlier weeks. Change it from Newsletters › All newsletters › Edit newsletter.', 'yinga-newsletters')); },
    save: function () { return null; },
  });
  blocks.registerBlockType('yinga/newsletter-list', {
    edit: function () { return box(__('Newsletter list', 'yinga-newsletters'), __('Every newsletter, newest first, grouped by month.', 'yinga-newsletters')); },
    save: function () { return null; },
  });
})(window.wp.blocks, window.wp.element, window.wp.i18n);
