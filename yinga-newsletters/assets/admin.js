/* global jQuery, wp, ynlAdmin */
// The "Add newsletter" form and the season photo pickers on the settings screen.
jQuery(function ($) {
  // --- Add newsletter ---
  var $form = $('.ynl-admin form.ynl-box');
  if ($form.length) {
    var $title = $('#ynl-title');
    $title.on('input', function () { $title.attr('data-edited', '1'); $('.ynl-sug').attr('hidden', true); });

    // A new date suggests a new title (unless it's been typed over) and the season's photo.
    $('#ynl-date').on('change', function () {
      $.getJSON(ynlAdmin.ajax, { action: 'ynl_suggest', _ajax_nonce: ynlAdmin.nonce, date: this.value, post: $form.find('input[name=post_id]').val() }, function (r) {
        if (!r || !r.success) return;
        if (!$title.attr('data-edited')) $title.val(r.data.title);
        var dupe = r.data.existing;
        $('.ynl-dupe').prop('hidden', !dupe);
        if (dupe) $('.ynl-dupe-link').attr('href', dupe.url).text(dupe.title);
        $('.ynl-season-name').text(r.data.season);
        $('input[name=season_photo]').val(r.data.photo);
        $('.ynl-season .ynl-img').html(r.data.photo_url ? $('<img alt="">').attr('src', r.data.photo_url) : $('<span class="ynl-none">').text(ynlAdmin.noPhoto));
      });
    });

    // File boxes show the chosen file's name, and accept a dropped file.
    $form.find('.ynl-drop').each(function () {
      var $drop = $(this), input = $drop.find('input[type=file]')[0];
      $(input).on('change', function () {
        var f = input.files[0];
        if (!f) return;
        $drop.find('.ynl-fname').text(f.name);
        $drop.find('.ynl-ic').text(/\.pdf$/i.test(f.name) ? 'PDF' : 'DOC');
        $drop.addClass('has-file');
      });
      $drop.on('dragover', function (e) { e.preventDefault(); $drop.addClass('is-over'); });
      $drop.on('dragleave drop', function () { $drop.removeClass('is-over'); });
      $drop.on('drop', function (e) {
        e.preventDefault();
        var dt = e.originalEvent.dataTransfer;
        if (dt && dt.files.length) { input.files = dt.files; $(input).trigger('change'); }
      });
    });

    // "Choose a different photo…" opens the media library.
    $form.find('.ynl-pick').on('click', function (e) {
      var $pick = $(this);
      if ($(e.target).is('input')) return;
      e.preventDefault();
      var frame = wp.media({ title: 'Choose a photo', library: { type: 'image' }, multiple: false, button: { text: 'Use this photo' } });
      frame.on('select', function () {
        var a = frame.state().get('selection').first().toJSON();
        var url = (a.sizes && (a.sizes.medium || a.sizes.full) || a).url;
        $pick.find('input[name=custom_photo]').val(a.id);
        $pick.find('.ynl-img').html($('<img alt="">').attr('src', url));
        $pick.find('.ynl-pick-text').text('Your choice');
        $pick.find('input[type=radio]').prop('checked', true);
      });
      frame.open();
    });

    $form.on('submit', function (e) {
      // Disabled buttons aren't submitted, so carry the pressed one's value over before disabling them.
      var b = e.originalEvent && e.originalEvent.submitter;
      if (b && b.name === 'when') $('<input type="hidden" name="when">').val(b.value).appendTo($form);
      $form.find('.ynl-working').removeAttr('hidden');
      setTimeout(function () { $form.find('button').prop('disabled', true); }, 0);
    });
  }

  // --- Settings: photos for each season ---
  $('.ynl-pick-photos').on('click', function (e) {
    e.preventDefault();
    var $input = $('#' + $(this).data('target'));
    var $thumbs = $('.ynl-thumbs[data-for="' + $(this).data('target') + '"]');
    var frame = wp.media({ title: 'Photos for this season', library: { type: 'image' }, multiple: 'add', button: { text: 'Use these photos' } });
    frame.on('open', function () {
      var sel = frame.state().get('selection');
      ($input.val() || '').split(',').filter(Boolean).forEach(function (id) { sel.add(wp.media.attachment(id)); });
    });
    frame.on('select', function () {
      var ids = [];
      $thumbs.empty();
      frame.state().get('selection').each(function (m) {
        var a = m.toJSON();
        ids.push(a.id);
        $thumbs.append($('<img alt="">').attr('src', (a.sizes && (a.sizes.thumbnail || a.sizes.full) || a).url));
      });
      $input.val(ids.join(','));
    });
    frame.open();
  });
});
