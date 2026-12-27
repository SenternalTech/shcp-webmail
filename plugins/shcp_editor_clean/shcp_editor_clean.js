// SPDX-License-Identifier: MIT
//
// Rebuilds HTML from an allowlist before TinyMCE 5.10.9 parses it: no data-* attribute
// (data-mce-* drives GHSA-vg35-5wq7-3x7w and GHSA-q742-qvgc-gc2f), no comment, and no
// raw-text element such as noscript (GHSA-w9jx-4g6g-rp7x), except a <style> whose CSS
// passes the same check as a style attribute. The input is parsed by
// DOMParser, which runs no script and loads nothing; the output is written by hand so
// every '<' and '>' in text and attribute values is escaped. The media plugin's
// placeholders are data-mce-* and iframes, so its dialog inserts nothing, as the washer would.
(function () {
  'use strict';

  var XHTML = 'http://www.w3.org/1999/xhtml';
  var DROP = /^(script|noscript|template|iframe|frame|frameset|object|embed|applet|svg|math|textarea|select|option|optgroup|datalist|button|input|form|title|head|meta|link|base|noembed|noframes|xmp|plaintext|listing|audio|video|source|track|param|canvas|picture|dialog|portal|slot)$/;
  var VOID = { br: 1, hr: 1, img: 1, col: 1, wbr: 1 };
  var COMMON = ['style', 'class', 'id', 'dir', 'lang', 'title', 'align', 'valign', 'width', 'height', 'bgcolor'];
  var CELL = ['colspan', 'rowspan', 'nowrap', 'scope', 'headers', 'abbr'];
  var TAGS = {
    a: ['href', 'target', 'rel', 'name'], blockquote: ['type', 'cite'], br: ['clear'], col: ['span'],
    colgroup: ['span'], del: ['datetime'], font: ['face', 'size', 'color'], hr: ['size', 'noshade'],
    img: ['src', 'alt', 'border', 'hspace', 'vspace'], ins: ['datetime'], li: ['type', 'value'],
    ol: ['type', 'start', 'reversed'], q: ['cite'], ul: ['type'], td: CELL, th: CELL,
    table: ['border', 'cellpadding', 'cellspacing', 'summary']
  };
  ('abbr address article aside b bdi bdo big caption center cite code dd dfn div dl dt em '
    + 'figcaption figure footer h1 h2 h3 h4 h5 h6 header i kbd main mark nav p pre s samp section '
    + 'small span strike strong sub sup tbody tfoot thead tr tt u var wbr').split(' ').forEach(function (t) {
    TAGS[t] = [];
  });
  var URL_ATTR = { href: 1, src: 1, cite: 1 };
  // insertContent places its caret with this, through a second setContent.
  var MARKER = /^<span id="mce_marker" data-mce-type="bookmark">(\uFEFF|&#xFEFF;)?<\/span>$/;
  // TinyMCE's paste plugin inserts a pasted or dropped image file as a blob: URL of this page.
  var BLOB = (function () {
    try {
      var u = URL.createObjectURL(new Blob());
      URL.revokeObjectURL(u);
      return u.slice(0, u.lastIndexOf('/') + 1);
    } catch (e) {
      return null;
    }
  })();
  var BAD_CSS = /expression\s*\(|javascript:|vbscript:|@import|-moz-binding|behavior\s*:|<|\\/i;

  // '$' too: insertContent swaps '{$caret}' in the raw string for a quoted span, which
  // would end an attribute value early.
  function esc(s, attr) {
    s = s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\u00a0/g, '&nbsp;').replace(/\$/g, '&#36;');
    return attr ? s.replace(/"/g, '&quot;') : s;
  }

  function safeUrl(v, image) {
    var t = v.replace(/[\u0000-\u0020\u007f-\u009f]+/g, '');
    var m = /^([a-z][a-z0-9+.\-]*):/i.exec(t);
    if (!m) {
      return true;
    }
    var scheme = m[1].toLowerCase();
    if (scheme === 'http' || scheme === 'https' || scheme === 'cid') {
      return true;
    }
    if (!image) {
      return scheme === 'mailto' || scheme === 'tel';
    }
    if (scheme === 'blob') {
      return BLOB !== null && v.indexOf(BLOB) === 0 && /^[0-9a-f\-]+$/i.test(v.slice(BLOB.length));
    }
    return scheme === 'data' && /^data:image\/(png|gif|jpeg|webp|bmp);base64,[a-z0-9+\/=]*$/i.test(t);
  }

  function safeCss(text) {
    if (BAD_CSS.test(text)) {
      return false;
    }
    var re = /url\s*\(\s*(["']?)([^"')]*)\1\s*\)/gi, m;
    while ((m = re.exec(text))) {
      if (!safeUrl(m[2], true)) {
        return false;
      }
    }
    return true;
  }

  function cleanStyle(el) {
    var st = el.style, names = [];
    for (var i = 0; i < st.length; i++) {
      names.push(st[i]);
    }
    names.forEach(function (p) {
      if (!safeCss(p + ':' + st.getPropertyValue(p))) {
        st.removeProperty(p);
      }
    });
    return st.cssText;
  }

  function attrValue(el, tag, name, value) {
    if (URL_ATTR[name]) {
      return safeUrl(value, tag === 'img' && name === 'src') ? value : null;
    }
    if (name === 'style') {
      return cleanStyle(el) || null;
    }
    if (name === 'class') {
      return value.split(/\s+/).filter(function (c) { return c && !/^mce/i.test(c); }).join(' ') || null;
    }
    if (name === 'id' || name === 'name') {
      return /^[A-Za-z_][\w\-:.]*$/.test(value) && !/^_?mce/i.test(value) ? value : null;
    }
    if (name === 'target') {
      return value === '_blank' ? value : null;
    }
    return value;
  }

  // Replies keep the original's CSS as Roundcube does; the element is written bare. Raw
  // text cannot carry an entity, so '$' is refused rather than escaped (insertContent's
  // {$caret} swap); '<' is in BAD_CSS. Selectors reach the whole draft, so nothing here
  // may fetch: a remote font or background per matching selector reads what is typed.
  function keepStyle(css) {
    if (css.indexOf('$') >= 0 || !safeCss(css) || /@(?!media\b)|image-set|\bimage\s*\(|cross-fade|\bsrc\s*\(/i.test(css)) {
      return false;
    }
    // Every url( must open data:image/ or cid: and close cleanly; anything else refuses the
    // element rather than escape the check (a quoted ')' or a comment inside the call).
    return !/url\s*\((?!\s*(["']?)(data:image\/|cid:)[^"'()\s]*\1\s*\))/i.test(css);
  }

  function walk(node, out) {
    for (var c = node.firstChild; c; c = c.nextSibling) {
      if (c.nodeType === 3) {
        out.push(esc(c.data));
      }
      if (c.nodeType !== 1 || c.namespaceURI !== XHTML || DROP.test(c.localName)) {
        continue;
      }
      var tag = c.localName;
      if (tag === 'style') {
        if (keepStyle(c.textContent)) {
          out.push('<style>' + c.textContent + '</style>');
        }
        continue;
      }
      if (!Object.prototype.hasOwnProperty.call(TAGS, tag)) {
        walk(c, out);
        continue;
      }
      out.push('<' + tag);
      var allowed = COMMON.concat(TAGS[tag]);
      for (var i = 0; i < c.attributes.length; i++) {
        var a = c.attributes[i];
        if (a.namespaceURI || allowed.indexOf(a.name) < 0) {
          continue;
        }
        var v = attrValue(c, tag, a.name, a.value);
        if (v !== null) {
          out.push(' ' + a.name + '="' + esc(v, true) + '"');
        }
      }
      out.push('>');
      if (!VOID[tag]) {
        // The parser eats one newline after <pre>; keep the author's.
        if (tag === 'pre' && c.firstChild && c.firstChild.nodeType === 3 && c.firstChild.data[0] === '\n') {
          out.push('\n');
        }
        walk(c, out);
        out.push('</' + tag + '>');
      }
    }
  }

  function once(html) {
    var doc = new DOMParser().parseFromString('<!DOCTYPE html><body>' + html, 'text/html');
    var out = [];
    walk(doc.body, out);
    return { html: out.join(''), text: doc.body.textContent };
  }

  // The result must be a fixpoint: what a second parse would change is markup the
  // first parse read differently, the shape mutation XSS needs. Failing that, text.
  function clean(html) {
    var prev = once(String(html)), next;
    for (var i = 0; i < 3; i++) {
      next = once(prev.html);
      if (next.html === prev.html) {
        return next.html;
      }
      prev = next;
    }
    return esc(prev.text);
  }

  window.shcp_editor_clean = clean;

  if (!window.rcmail) {
    return;
  }
  rcmail.addEventListener('editor-init', function (e) {
    var conf = e.config, preprocess = conf.paste_preprocess, setup = conf.setup;
    // Ahead of the paste plugin's own filters, which put the HTML into a live
    // element once anything listens for PastePostProcess.
    conf.paste_preprocess = function (plugin, args) {
      if (preprocess) {
        preprocess.call(this, plugin, args);
      }
      args.content = clean(args.content);
    };
    conf.setup = function (ed) {
      if (setup) {
        setup.call(this, ed);
      }
      // Paste, drop, source view, insertContent and setContent all pass here. 'raw' is
      // TinyMCE's own undo levels, already cleaned. 'text' is not escaped by TinyMCE.
      ed.on('BeforeSetContent', function (ev) {
        if (typeof ev.content === 'string' && ev.format !== 'raw' && !MARKER.test(ev.content)) {
          ev.content = clean(ev.content);
        }
      });
      // A drop the paste plugin leaves to the browser (no caret at the point) would be
      // inserted unclean. A move inside the editor carries only its own, cleaned content.
      var internal = false;
      ed.on('dragstart', function () { internal = true; });
      ed.on('dragend', function () { internal = false; });
      ed.on('init', function () {
        ed.on('drop', function (ev) {
          if (!internal && !ev.isDefaultPrevented()) {
            ev.preventDefault();
          }
          internal = false;
        });
      });
    };
  });
})();
