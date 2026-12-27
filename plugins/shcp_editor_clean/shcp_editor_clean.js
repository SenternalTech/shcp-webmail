// SPDX-License-Identifier: MIT
//
// Rebuilds HTML from an allowlist before TinyMCE 5.10.9 parses it: no data-* attribute
// (data-mce-* drives GHSA-vg35-5wq7-3x7w and GHSA-q742-qvgc-gc2f), no comment, and no
// raw-text element such as noscript (GHSA-w9jx-4g6g-rp7x). The input is parsed by
// DOMParser, which runs no script and loads nothing; the output is written by hand so
// every '<' and '>' in text and attribute values is escaped.
(function () {
  'use strict';

  var XHTML = 'http://www.w3.org/1999/xhtml';
  var DROP = /^(script|style|noscript|template|iframe|frame|frameset|object|embed|applet|svg|math|textarea|select|option|optgroup|datalist|button|input|form|title|head|meta|link|base|noembed|noframes|xmp|plaintext|listing|audio|video|source|track|param|canvas|picture|dialog|portal|slot)$/;
  var VOID = { br: 1, hr: 1, img: 1, col: 1, wbr: 1 };
  var COMMON = ['style', 'class', 'id', 'dir', 'lang', 'title', 'align', 'valign', 'width', 'height', 'bgcolor'];
  var CELL = ['colspan', 'rowspan', 'nowrap', 'scope', 'headers', 'abbr'];
  var TAGS = {
    a: ['href', 'target', 'rel'], blockquote: ['type', 'cite'], br: ['clear'], col: ['span'],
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
    if (name === 'id') {
      return /^[A-Za-z_][\w\-:.]*$/.test(value) && !/^_?mce/i.test(value) ? value : null;
    }
    if (name === 'target') {
      return value === '_blank' ? value : null;
    }
    return value;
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
    };
  });
})();
