/* global jQuery, wp, ynlAdmin, ynlSeasonPhotos */
// The "Add newsletter" form and the season photo pickers on the settings screen.
jQuery(function ($) {
  // --- Add newsletter ---
  var $form = $('.ynl-admin form.ynl-box');
  if ($form.length) {
    var $title = $('#ynl-title');
    $title.on('input', function () { $title.attr('data-edited', '1'); $('.ynl-sug').attr('hidden', true); });

    // A new date suggests a new title (unless it's been typed over) and the season's photo.
    var suggestionRequest;
    var $dupeNotice = $form.find('.ynl-dupe');
    $('#ynl-date').on('change', function () {
      var input = this;
      var date = input.value;
      if (suggestionRequest) suggestionRequest.abort();
      $dupeNotice.prop('hidden', true);
      if (!date) return;
      suggestionRequest = $.getJSON(ynlAdmin.ajax, { action: 'ynl_suggest', _ajax_nonce: ynlAdmin.nonce, date: date, post: $form.find('input[name=post_id]').val() }, function (r) {
        if (input.value !== date || !r || !r.success) return;
        if (!$title.attr('data-edited')) $title.val(r.data.title);
        var dupe = r.data.existing;
        if (dupe) {
          $dupeNotice.find('.ynl-dupe-date').text(dupe.date);
          $dupeNotice.find('.ynl-dupe-link').attr('href', dupe.url);
          $dupeNotice.prop('hidden', false);
        }
        $('.ynl-season-name').text(r.data.season);
        $('input[name=season_photo]').val(r.data.photo);
        $('.ynl-season .ynl-img').html(r.data.photo_url ? $('<img alt="">').attr('src', r.data.photo_url) : $('<span class="ynl-none">').text(ynlAdmin.noPhoto));
      });
    });

    // File boxes show the chosen file's name, and accept a dropped file.
    $form.on('change', '.ynl-drop input[type=file]', function () {
      var file = this.files[0];
      if (!file) return;
      this.setCustomValidity('');
      var $drop = $(this).closest('.ynl-drop');
      $drop.find('.ynl-fname').text(file.name);
      $drop.find('.ynl-ic').text(/\.pdf$/i.test(file.name) ? 'PDF' : 'DOC');
      $drop.addClass('has-file');
    }).on('dragover', '.ynl-drop', function (e) {
      e.preventDefault();
      $(this).addClass('is-over');
    }).on('dragleave drop', '.ynl-drop', function (e) {
      $(this).removeClass('is-over');
      if (e.type === 'drop') {
        e.preventDefault();
        var dt = e.originalEvent.dataTransfer;
        if (dt && dt.files.length === 1) {
          var input = $(this).find('input[type=file]')[0];
          input.files = dt.files;
          $(input).trigger('change');
        }
      }
    });

    var extraIndex = $form.find('.ynl-extra').length;
    $form.on('click', '.ynl-extra-add', function () {
      var markup = $('#ynl-extra-template').html().replace(/__INDEX__/g, String(extraIndex++));
      $(markup).appendTo($form.find('.ynl-extra-list')).find('input[type=text]').trigger('focus');
    }).on('click', '.ynl-extra-remove', function () {
      var $row = $(this).closest('.ynl-extra');
      var $next = $row.next('.ynl-extra').find('input[type=text]');
      var $previous = $row.prev('.ynl-extra').find('input[type=text]');
      $row.remove();
      ($next.length ? $next : $previous.length ? $previous : $form.find('.ynl-extra-add')).trigger('focus');
    }).on('click', '.ynl-extra-media', function () {
      var $row = $(this).closest('.ynl-extra');
      var frame = wp.media({ title: ynlAdmin.choosePdf, library: { type: 'application/pdf' }, multiple: false, button: { text: ynlAdmin.usePdf } });
      frame.on('select', function () {
        var pdf = frame.state().get('selection').first().toJSON();
        $row.find('.ynl-extra-id').val(pdf.id);
        var input = $row.find('input[type=file]')[0];
        input.value = '';
        input.setCustomValidity('');
        $row.find('.ynl-drop').addClass('has-file');
        $row.find('.ynl-fname').text(pdf.filename);
        $row.find('.ynl-ic').text('PDF');
      });
      frame.open();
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
      var missing = $form.find('.ynl-extra').filter(function () {
        return !Number($(this).find('.ynl-extra-id').val()) && !$(this).find('input[type=file]')[0].files.length;
      }).find('input[type=file]')[0];
      if (missing) {
        e.preventDefault();
        missing.setCustomValidity(ynlAdmin.needFile);
        missing.reportValidity();
        return;
      }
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
    var single = $(this).data('single') === 1;
    var $clear = $(this).siblings('.ynl-clear-photo');
    var frame = wp.media({
      title: single ? ynlSeasonPhotos.choose : 'Photos for this season',
      library: { type: 'image' },
      multiple: single ? false : 'add',
      button: { text: single ? ynlSeasonPhotos.use : 'Use these photos' }
    });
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
      $clear.prop('hidden', !ids.length);
    });
    frame.open();
  });
  $('.ynl-clear-photo').on('click', function () {
    var $cell = $(this).closest('.ynl-single-photo');
    $cell.find('input[type=hidden]').val('');
    $cell.find('.ynl-thumbs').empty();
    $(this).prop('hidden', true);
    $cell.find('.ynl-pick-photos').trigger('focus');
  });
});
