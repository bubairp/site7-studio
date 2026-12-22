/**
 * Library → Add to library: "Make preview" (docs/64 §5). The stage shows the entry's preview page in an iframe
 * (1280 px wide, drawn at half size, visible so the page's on-scroll effects run); the picture is taken inside it
 * with modern-screenshot (loaded into the iframe), and sent as "preview" to library-publish/preview.
 * What is taken: a card's three sample cards, a Saved Section, or an Entry template's top (16:9, below its bar).
 */
(function () {
  var stage = document.querySelector('[data-site7-preview-stage]');
  if (!stage) {
    return;
  }
  var frame = stage.querySelector('iframe');
  var button = document.querySelector('[data-site7-make-preview]');
  var status = document.querySelector('[data-site7-preview-status]');
  var image = document.querySelector('[data-site7-preview-image]');
  var empty = document.querySelector('[data-site7-preview-empty]');
  var type = stage.getAttribute('data-type');
  var lib = stage.getAttribute('data-lib');
  var entryId = stage.getAttribute('data-entry');
  // A feature's page (docs/65 §2) sends its handle to its own action
  var action = stage.getAttribute('data-action') || 'site7-studio/library-publish/preview';
  var idName = stage.getAttribute('data-id-name') || 'entryId';
  var idValue = stage.getAttribute('data-id') || entryId;

  function say(text, kind) {
    status.textContent = text;
    status.className = 'site7-preview-status' + (kind ? ' ' + kind : ' light');
  }

  function loadLibrary(win, doc) {
    if (win.modernScreenshot) {
      return Promise.resolve();
    }
    return new Promise(function (resolve, reject) {
      var script = doc.createElement('script');
      script.src = lib;
      script.onload = resolve;
      script.onerror = function () { reject(new Error('the picture library did not load')); };
      doc.head.appendChild(script);
    });
  }

  // A <picture>'s <source> (WebP) is what shows, but the screenshot copies the <img> alone: give the <img> the
  // file the browser picked, and take the sources out (in this iframe only)
  function flattenPictures(doc) {
    Array.prototype.forEach.call(doc.querySelectorAll('picture'), function (picture) {
      var img = picture.querySelector('img');
      if (img && img.currentSrc && img.currentSrc !== img.src) {
        img.src = img.currentSrc;
      }
      if (img) {
        img.removeAttribute('srcset');
        img.removeAttribute('sizes');
      }
      Array.prototype.forEach.call(picture.querySelectorAll('source'), function (source) {
        source.remove();
      });
    });
    Array.prototype.forEach.call(doc.querySelectorAll('img[srcset]'), function (img) {
      if (img.currentSrc) {
        img.src = img.currentSrc;
      }
      img.removeAttribute('srcset');
      img.removeAttribute('sizes');
    });
  }

  // Alpine's short attributes (:class, @click, x-on:click…) aren't valid XML names: the screenshot is drawn through
  // an SVG, and one such attribute makes the whole picture blank. Take them out (in this iframe only; Alpine has
  // already bound them)
  function dropScriptAttributes(doc) {
    var keep = /^(xmlns(:|$)|xlink:|xml:)/;
    Array.prototype.forEach.call(doc.querySelectorAll('*'), function (el) {
      Array.prototype.slice.call(el.attributes).forEach(function (attr) {
        if (!keep.test(attr.name) && !/^[A-Za-z_][\w.\-]*$/.test(attr.name)) {
          el.removeAttribute(attr.name);
        }
      });
    });
  }

  // Every picture loaded (lazy ones too) and the fonts ready
  function settle(doc) {
    var waits = [];
    flattenPictures(doc);
    dropScriptAttributes(doc);
    Array.prototype.forEach.call(doc.images, function (img) {
      if (img.loading === 'lazy') {
        img.loading = 'eager';
      }
      if (!img.complete) {
        waits.push(new Promise(function (resolve) {
          img.addEventListener('load', resolve, { once: true });
          img.addEventListener('error', resolve, { once: true });
          setTimeout(resolve, 8000);
        }));
      }
    });
    return Promise.all(waits).then(function () {
      return doc.fonts ? doc.fonts.ready : null;
    }).then(function () {
      return new Promise(function (resolve) { setTimeout(resolve, 600); });
    });
  }

  function target(doc) {
    if (type === 'card') {
      return doc.querySelector('.builder-cl-items');
    }
    if (type === 'section') {
      return doc.querySelector('[data-site7-preview]');
    }
    // A feature's list page: its top as a visitor sees it (the banner sits in the header, above main)
    if (type === 'feature') {
      return doc.body;
    }
    return doc.querySelector('main') || doc.body;
  }

  // An Entry template: its top, 16:9, below the "Entry template: …" bar
  function crop(canvas, el) {
    var bar = Array.prototype.find.call(el.children, function (node) {
      return /^Entry template:/.test((node.textContent || '').trim());
    });
    var ratio = canvas.width / el.getBoundingClientRect().width;
    var top = bar ? Math.round((bar.getBoundingClientRect().bottom - el.getBoundingClientRect().top) * ratio) : 0;
    var width = canvas.width;
    var height = Math.min(Math.round(width * 9 / 16), canvas.height - top);
    var out = document.createElement('canvas');
    out.width = width;
    out.height = height;
    out.getContext('2d').drawImage(canvas, 0, top, width, height, 0, 0, width, height);
    return out;
  }

  function make() {
    var doc = frame.contentDocument;
    var win = frame.contentWindow;
    if (!doc || !win) {
      say(Craft.t('site7-studio', 'The page isn’t loaded yet.'), 'error');
      return;
    }
    button.disabled = true;
    button.classList.add('loading');
    say(Craft.t('site7-studio', 'Taking the picture…'));
    settle(doc)
      .then(function () { return loadLibrary(win, doc); })
      .then(function () {
        var el = target(doc);
        if (!el) {
          throw new Error(Craft.t('site7-studio', 'nothing to take on the page'));
        }
        return win.modernScreenshot.domToCanvas(el, {
          scale: 1,
          backgroundColor: win.getComputedStyle(doc.body).backgroundColor,
        }).then(function (canvas) {
          // An Entry template's or a feature list page's top, 16:9
          return type === 'template' || type === 'feature' ? crop(canvas, el) : canvas;
        });
      })
      .then(function (canvas) {
        return new Promise(function (resolve, reject) {
          canvas.toBlob(function (blob) {
            blob ? resolve(blob) : reject(new Error('the picture is empty'));
          }, 'image/webp', 0.9);
        });
      })
      .then(function (blob) {
        var data = new FormData();
        data.append(idName, idValue);
        data.append('preview', blob, 'preview.webp');
        return Craft.sendActionRequest('POST', action, { data: data });
      })
      .then(function (response) {
        if (response.data.image) {
          image.src = response.data.image;
          image.hidden = false;
          if (empty) {
            empty.hidden = true;
          }
        }
        say(response.data.message || Craft.t('site7-studio', 'Preview saved.'), 'success');
      })
      .catch(function (e) {
        var message = (e.response && e.response.data && e.response.data.message) || e.message || String(e);
        say(Craft.t('site7-studio', 'The picture couldn’t be made: {message}', { message: message }), 'error');
      })
      .then(function () {
        button.disabled = false;
        button.classList.remove('loading');
      });
  }

  frame.addEventListener('load', function () {
    button.disabled = false;
    say(Craft.t('site7-studio', 'The page is ready.'));
  });
  button.addEventListener('click', make);
})();
