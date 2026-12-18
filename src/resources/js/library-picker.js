/**
 * Site7 Studio: "Add from library" in the builder field (Site7 Engine docs/28 §7).
 *
 * Every Matrix field that takes Containers gets the button next to Craft's own add buttons. It lists the section
 * library; picking one installs it when needed (as a Saved Section) and then lets Craft duplicate its Containers
 * into this field, the same way Craft's own "Duplicate" does, so the page gets its own copy, in its draft.
 */
(function ($) {
  if (typeof Craft === 'undefined' || typeof Garnish === 'undefined') {
    return;
  }

  var BTN = 'site7-library-btn';
  var t = function (s, p) { return Craft.t('site7-studio', s, p); };

  function scan() {
    $('.matrix-field').each(function () {
      var $field = $(this);
      var matrix = $field.data('matrix');
      if (!matrix || !matrix.entryTypesByHandle || !matrix.entryTypesByHandle.builderContainer) {
        return;
      }
      // The old block browser's "Add Section" (pattern-matrix.js), if it got here first: Craft's own buttons back
      if ($field.hasClass('site7-matrix-override')) {
        $field.children('.site7-btn-group').remove();
        $field.removeClass('site7-matrix-override').closest('.field').removeClass('site7-matrix-override');
      }
      var $buttons = $field.children('.buttons').first();
      if (!$buttons.length || $buttons.children('.' + BTN).length) {
        return;
      }
      $('<button type="button" class="btn dashed icon">')
        .addClass(BTN)
        .attr('data-icon', 'book')
        .text(t('Add from library'))
        .appendTo($buttons)
        .on('click', function (e) {
          e.preventDefault();
          e.stopPropagation();
          open(matrix);
        });
    });
  }

  function open(matrix) {
    var $modal = $('<div class="modal elementselectormodal site7-library-modal"/>');
    var $body = $('<div class="body"/>').appendTo($modal);
    var $search = $('<input type="search" class="text fullwidth" autocomplete="off">')
      .attr('placeholder', t('Search'))
      .attr('aria-label', t('Search'));
    $('<div class="site7-library-search"/>').append($search).appendTo($body);
    var $grid = $('<div class="site7-library-grid" role="list"/>').appendTo($body);
    var $status = $('<p class="light site7-library-status"/>').text(t('Loading…')).appendTo($body);
    var $footer = $('<div class="footer"/>').appendTo($modal);
    var $cancel = $('<button type="button" class="btn">').text(t('Cancel'));
    $('<div class="buttons right"/>').append($cancel).appendTo($footer);

    var modal = new Garnish.Modal($modal, {
      onHide: function () { modal.destroy(); $modal.remove(); },
    });
    $cancel.on('click', function () { modal.hide(); });

    var canInstall = false;
    Craft.sendActionRequest('GET', 'site7-studio/section-library/list').then(function (r) {
      var list = r.data.packages || [];
      canInstall = !!r.data.canInstall;
      $status.text(list.length ? '' : t('No sections in the library yet.'));
      list.forEach(function (p) {
        var $item = $('<button type="button" class="site7-library-item" role="listitem"/>')
          .data('package', p)
          .attr('data-search', (p.title + ' ' + p.category).toLowerCase());
        var $thumb = $('<span class="site7-library-thumb"/>').appendTo($item);
        if (p.image) {
          $('<img alt="" loading="lazy">').attr('src', p.image).appendTo($thumb);
        }
        $('<span class="site7-library-title"/>').text(p.title).appendTo($item);
        var note = p.off ? t('Uses an element that is switched off')
          : (p.installed ? '' : (canInstall ? t('Installs first') : t('Not installed')));
        if (note) {
          $('<span class="light site7-library-note"/>').text(note).appendTo($item);
        }
        $item.prop('disabled', !usable(p));
        $item.appendTo($grid);
      });
      $search.trigger('focus');
    }).catch(function () {
      $status.text(t('The library couldn’t be loaded.'));
    });

    $search.on('input', function () {
      var q = $search.val().trim().toLowerCase();
      $grid.children().each(function () {
        this.hidden = q !== '' && this.getAttribute('data-search').indexOf(q) === -1;
      });
    });

    $grid.on('click', '.site7-library-item', function () {
      var p = $(this).data('package');
      $grid.children().prop('disabled', true);
      $status.text(t('Adding “{title}”…', { title: p.title }));
      insert(matrix, p).then(function () {
        modal.hide();
      }).catch(function (e) {
        var message = (e && e.response && e.response.data && e.response.data.message) || (e && e.message) || t('It couldn’t be added.');
        $status.text('');
        Craft.cp.displayError(message);
        $grid.children().each(function () {
          this.disabled = !usable($(this).data('package'));
        });
      });
    });

    function usable(p) {
      return !p.off && (p.installed || canInstall);
    }
  }

  /**
   * What Craft's own Paste does (MatrixInput.pasteEntries), without touching the clipboard: make sure there is a
   * draft, duplicate the Containers into this field, render them and add them at the end.
   */
  async function insert(matrix, p) {
    var r = await Craft.sendActionRequest('POST', 'site7-studio/section-library/prepare', { data: { handle: p.handle } });
    var editor = matrix.elementEditor;
    if (editor) {
      await editor.setFormValue(matrix.settings.baseInputName, '*');
    }
    var dup = await Craft.sendActionRequest('POST', 'elements/bulk-duplicate', {
      data: {
        elements: r.data.elements,
        newAttributes: {
          primaryOwnerId: matrix.settings.ownerId,
          ownerId: matrix.settings.ownerId,
          fieldId: matrix.settings.fieldId,
          siteId: matrix.settings.siteId,
        },
      },
    });
    var ids = (dup.data.newElements || []).map(function (e) { return e.id; });
    var rendered = await Craft.sendActionRequest('POST', 'matrix/render-blocks', {
      data: { entryIds: ids, siteId: matrix.settings.siteId, namespace: matrix.settings.namespace },
    });
    if (editor) {
      await editor.pause();
    }
    try {
      var $entries = $(rendered.data.blockHtml);
      matrix.$entriesContainer.append($entries);
      await Craft.appendHeadHtml(rendered.data.headHtml);
      await Craft.appendBodyHtml(rendered.data.bodyHtml);
      Craft.initUiElements($entries);
      $entries.each(function (i, node) {
        if (node.nodeType === 1) {
          var $entry = $(node);
          new Craft.MatrixInput.Entry(matrix, $entry);
          matrix.trigger('entryAdded', { $entry: $entry });
        }
      });
      if (matrix.entrySort) {
        matrix.entrySort.addItems($entries);
      }
      matrix.entrySelect.addItems($entries);
      matrix.updateAddEntryBtn();
      Garnish.scrollContainerToElement($entries.first());
    } finally {
      if (editor) {
        editor.resume();
      }
    }
    Craft.cp.displaySuccess(t('“{title}” added.', { title: r.data.title }));
    if (r.data.todo && r.data.todo.length) {
      Craft.cp.displayNotice(r.data.todo.join(' '));
    }
  }

  Garnish.$doc.ready(function () {
    scan();
    // Fields come and go (slideouts, tabs, new entries): look again when the page changes
    new MutationObserver(function () {
      clearTimeout(scan.timer);
      scan.timer = setTimeout(scan, 200);
    }).observe(document.body, { childList: true, subtree: true });
  });
})(jQuery);
