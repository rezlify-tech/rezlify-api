/* Only in the builder's edit view: tapping a word or picture tells the builder which one it was. */
(function () {
  // Which tool is in the hand: "text" changes words here; "select" and "comment" point at parts; "draw" marks an area.
  // The builder says which in a message, so changing tools loads nothing. With none, the page behaves like itself.
  var tool = "none";
  var selected = null;
  var style = document.createElement("style");
  style.setAttribute("data-rz-tool", "");
  var held =
    "*{cursor:pointer!important}[data-rz-on]{outline:2px dashed #1dcf9f!important;outline-offset:2px!important}[data-rz-sel]{outline:3px solid #0a7a55!important;outline-offset:2px!important}img[data-rz-on],img[data-rz-sel]{outline-offset:-4px!important}" +
    // Room to scroll the last part of the page above the builder's floating tools.
    "html{padding-bottom:96px!important}";
  // Hidden parts stay in sight while editing by hand, faded, so they can be shown again.
  var faded = "[data-rz-hidden]{display:revert!important;opacity:.3!important}";
  document.head.appendChild(style);

  function number(node) {
    var before = node.previousSibling;
    return node.nodeType === 3 && before && before.nodeType === 8 && /^rzt:\d+$/.test(before.data) ? Number(before.data.slice(4)) : null;
  }

  function select(el) {
    if (selected) selected.removeAttribute("data-rz-sel");
    selected = el;
    if (el) el.setAttribute("data-rz-sel", "");
  }

  function words(el) {
    return (el.innerText || el.textContent || "").replace(/\s+/g, " ").trim().slice(0, 60);
  }

  // A part of the page as its owner would name it.
  function describe(el) {
    var tag = el.tagName;
    var said = words(el);
    if (tag === "IMG") return "picture" + (el.alt ? " of \u201c" + el.alt.slice(0, 60) + "\u201d" : "");
    var kind = /^H[1-6]$/.test(tag) ? "heading"
      : tag === "BUTTON" ? "button"
      : tag === "A" ? "link"
      : /^(INPUT|TEXTAREA|SELECT|LABEL)$/.test(tag) ? "form field"
      : tag === "FORM" ? "form"
      : tag === "NAV" ? "menu"
      : tag === "FOOTER" ? "footer"
      : /^(P|LI|SPAN|STRONG|EM|SMALL|B|TD|TH)$/.test(tag) ? "text"
      : "section";
    if (kind === "section") {
      var head = el.querySelector && el.querySelector("h1,h2,h3");
      if (head) return "section headed \u201c" + words(head) + "\u201d";
    }
    if (kind === "form field") said = el.name || el.placeholder || said;
    return kind + (said ? (kind === "section" ? " that says" : "") + " \u201c" + said + "\u201d" : "");
  }

  function pointed(x, y) {
    var el = document.elementFromPoint(x, y);
    if (!el || el === document.documentElement || el === document.body) return null;
    return el.closest("a,button,h1,h2,h3,h4,h5,h6,p,li,label") || el;
  }

  // What sits inside the marked area.
  function inside(box) {
    var found = [];
    var all = document.body.querySelectorAll("h1,h2,h3,h4,h5,h6,p,li,a,button,img,input,textarea,select,table,figure");
    for (var i = 0; i < all.length && found.length < 4; i++) {
      var r = all[i].getBoundingClientRect();
      var x = r.left + r.width / 2;
      var y = r.top + r.height / 2;
      if (r.width && x >= box.x && x <= box.x + box.w && y >= box.y && y <= box.y + box.h) found.push(describe(all[i]));
    }
    if (!found.length) {
      var el = pointed(box.x + box.w / 2, box.y + box.h / 2);
      if (el) found.push(describe(el));
    }
    return found;
  }

  // Designing: one element is chosen, and the builder is told what it is and how it looks.
  var chosen = null;

  function hex(colour) {
    var m = /rgba?\((\d+), (\d+), (\d+)(?:, ([\d.]+))?/.exec(colour || "");
    if (!m || m[4] === "0") return "";
    return "#" + [m[1], m[2], m[3]].map(function (n) { return ("0" + Number(n).toString(16)).slice(-2); }).join("");
  }

  function texts(el) {
    var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    var found = [];
    for (var node = walker.nextNode(); node && found.length < 6; node = walker.nextNode()) {
      if (number(node) !== null) found.push({ index: number(node), was: node.textContent.replace(/\s+/g, " ").trim() });
    }
    return found;
  }

  function own(el) {
    for (var child = el.firstChild; child; child = child.nextSibling) if (number(child) !== null) return true;
    return false;
  }

  function sections() {
    return Array.prototype.map.call(document.querySelectorAll("[data-rz-sec]"), function (s) {
      var head = s.querySelector("h1,h2,h3,h4");
      return (head ? words(head) : words(s)) || "Pictures";
    });
  }

  function choose(el) {
    while (el && !el.hasAttribute("data-rz-el")) el = el.parentElement;
    if (!el || el === document.body) return;
    chosen = el;
    select(el);
    // On a small screen the tools float over the bottom of the page: the chosen part is moved clear of them.
    var box = el.getBoundingClientRect();
    if (box.bottom > window.innerHeight - 84 && box.top > 12) window.scrollBy({ top: Math.min(box.bottom - window.innerHeight + 84, box.top - 12), behavior: "instant" });
    report(el);
  }

  // Tells the builder what the chosen part is and how it looks now.
  function report(el) {
    var at = el.getAttribute("data-rz-el").split(":");
    var tag = el.tagName.toLowerCase();
    var css = getComputedStyle(el);
    var kind = tag === "img" ? "picture" : tag === "a" || tag === "button" ? "button" : own(el) || /^(h[1-6]|p|li|span|strong|em|small|b|label)$/.test(tag) ? "text" : "box";
    var section = el.hasAttribute("data-rz-sec");
    var label = section ? sections()[Array.prototype.indexOf.call(document.querySelectorAll("[data-rz-sec]"), el)] : words(el);
    parent.postMessage({
      rz: "el", el: Number(at[0]), key: at[1], tag: tag, kind: kind, section: section, label: label,
      texts: kind === "text" || kind === "button" ? texts(el) : [],
      img: tag === "img" ? { index: Number(el.getAttribute("data-rz-img")), src: el.getAttribute("src"), alt: el.getAttribute("alt") || "" } : null,
      href: tag === "a" ? el.getAttribute("href") || "" : null,
      look: {
        color: hex(css.color), background: hex(css.backgroundColor), size: Math.round(parseFloat(css.fontSize)),
        weight: Number(css.fontWeight) >= 600 ? 700 : 400, italic: css.fontStyle === "italic", align: css.textAlign === "start" ? "left" : css.textAlign,
        picture: /url\(/.test(el.style.backgroundImage)
      },
      hidden: el.hasAttribute("data-rz-hidden"), changed: el.hasAttribute("data-rz-was"),
      inSection: !section && !!el.closest("[data-rz-sec]"), sections: sections(), y: Math.round(window.scrollY)
    }, "*");
  }

  var FONTS = {
    sans: 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
    serif: 'Georgia, "Times New Roman", serif',
    rounded: 'ui-rounded, "SF Pro Rounded", Nunito, system-ui, sans-serif',
    mono: "ui-monospace, Menlo, Consolas, monospace"
  };

  // A change is shown on the page straight away; the builder saves it behind.
  // After parts have moved, the numbers on the page are old: nothing is chosen until it has loaded again.
  var stale = false;

  function look(target, set) {
    function put(name, value) { target.style.setProperty(name, value, "important"); }
    if (!target.hasAttribute("data-rz-was")) target.setAttribute("data-rz-was", target.getAttribute("style") || "");
    if (set.color) put("color", set.color);
    if (set.background) { put("background-color", set.background); put("background-image", "none"); }
    if (set.size) { put("font-size", set.size + "px"); put("line-height", set.size >= 24 ? "1.2" : "1.5"); }
    if (set.weight) put("font-weight", String(set.weight));
    if (set.italic !== undefined) put("font-style", set.italic ? "italic" : "normal");
    if (set.align) put("text-align", set.align);
    if (FONTS[set.font]) put("font-family", FONTS[set.font]);
    if (set.radius !== undefined) put("border-radius", set.radius + "px");
    if (set.space !== undefined) { put("padding-top", set.space + "px"); put("padding-bottom", set.space + "px"); }
    if (set.height !== undefined) { put("height", set.height === "auto" ? "auto" : set.height + "px"); put("object-fit", "cover"); }
    if (set.focus) put("object-position", set.focus);
  }

  // Every element that looks like this one.
  function alike(el) {
    return Array.prototype.filter.call(document.body.getElementsByTagName(el.tagName), function (other) {
      return other.getAttribute("class") === el.getAttribute("class");
    });
  }

  function move(action) {
    var all = document.querySelectorAll("[data-rz-sec]");
    var i = Array.prototype.indexOf.call(all, chosen);
    if (i < 0) return;
    if (action === "up" && all[i - 1]) all[i - 1].parentNode.insertBefore(chosen, all[i - 1]);
    else if (action === "down" && all[i + 1]) chosen.parentNode.insertBefore(all[i + 1], chosen);
    else if (action === "remove") chosen.remove();
    else if (action === "duplicate") {
      var copy = chosen.cloneNode(true);
      [copy].concat(Array.prototype.slice.call(copy.querySelectorAll("[id],[data-rz-sel]"))).forEach(function (n) {
        n.removeAttribute("id");
        n.removeAttribute("data-rz-sel");
      });
      chosen.parentNode.insertBefore(copy, chosen.nextSibling);
    } else return;
    select(null);
    chosen = null;
    stale = true;
  }

  function write(list) {
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (var node = walker.nextNode(); node; node = walker.nextNode()) {
      for (var i = 0; i < list.length; i++) {
        if (number(node) === list[i].index) node.textContent = list[i].text;
      }
    }
  }

  function paint(data) {
    if (data.words) write(data.words);
    if (!chosen) return;
    var action = data.action;
    if (action === "up" || action === "down" || action === "duplicate" || action === "remove") return move(action);
    if (action === "hide") chosen.setAttribute("data-rz-hidden", "1");
    if (action === "show") chosen.removeAttribute("data-rz-hidden");
    if (action === "reset") {
      if (chosen.hasAttribute("data-rz-was")) {
        chosen.setAttribute("style", chosen.getAttribute("data-rz-was"));
        chosen.removeAttribute("data-rz-was");
      }
      chosen.removeAttribute("data-rz-hidden");
    }
    if (data.href && chosen.tagName === "A") chosen.setAttribute("href", data.href);
    if (data.set) (data.all ? alike(chosen) : [chosen]).forEach(function (one) { look(one, data.set); });
    report(chosen);
  }

  // A whole-website choice: the stylesheets it would give are laid in place of the page's own.
  function wear(sheets) {
    Array.prototype.forEach.call(document.querySelectorAll('link[rel="stylesheet"]'), function (link) {
      var name = String(link.getAttribute("href")).split("?")[0].replace(/^(\.\.?\/)+/, "");
      if (typeof sheets.files[name] !== "string") return;
      var ours = link.previousElementSibling;
      if (!ours || ours.getAttribute("data-rz-look") !== name) {
        ours = document.createElement("style");
        ours.setAttribute("data-rz-look", name);
        link.parentNode.insertBefore(ours, link);
      }
      ours.textContent = sheets.files[name];
      link.disabled = true;
    });
    Array.prototype.filter.call(document.querySelectorAll("style"), function (one) {
      return !Array.prototype.some.call(one.attributes, function (a) { return a.name.indexOf("data-rz") === 0; });
    }).forEach(function (one, i) {
      if (typeof sheets.blocks[i] === "string") one.textContent = sheets.blocks[i];
    });
  }

  // Changing words and designing both choose one part of the page.
  function editing() { return tool === "text" || tool === "design"; }

  function hold(next) {
    if (next === tool) return;
    tool = next;
    select(null);
    chosen = null;
    if (over) over.removeAttribute("data-rz-on");
    over = null;
    style.textContent = tool === "none" ? "" : held + (editing() ? faded : "");
  }

  var waiting = false;
  window.addEventListener("scroll", function () {
    if (waiting) return;
    waiting = true;
    setTimeout(function () {
      waiting = false;
      parent.postMessage({ rz: "scroll", y: Math.round(window.scrollY) }, "*");
    }, 120);
  }, { passive: true });

  function ready() {
    parent.postMessage({ rz: "ready", page: location.pathname.split("/").pop() || "index.html" }, "*");
  }
  if (document.readyState === "complete") ready();
  else window.addEventListener("load", ready);

  window.addEventListener(
    "click",
    function (e) {
      if (tool === "none") {
        // A link to another of their pages keeps the preview able to take a tool.
        var to = e.target.closest && e.target.closest("a[href]");
        if (to && /^[a-z0-9_-]+\.html(#.*)?$/i.test(to.getAttribute("href"))) {
          e.preventDefault();
          var next = new URL(to.getAttribute("href"), location.href);
          next.search = location.search;
          location.href = next.href;
          return;
        }
        // A tap on a section opens its design tools. Anything that does something of its own still does it.
        var band = e.target.closest && e.target.closest("[data-rz-sec]");
        if (band && !e.target.closest("a,button,input,textarea,select,label,summary,video,audio,[onclick],[role=button],[role=tab]")
          && getComputedStyle(e.target).cursor !== "pointer" && !String(window.getSelection())) {
          parent.postMessage({ rz: "open", el: Number(band.getAttribute("data-rz-el").split(":")[0]) }, "*");
        }
        return;
      }
      e.preventDefault();
      e.stopImmediatePropagation();
      if (editing() && stale) return;
      if (!editing()) {
        var part = pointed(e.clientX, e.clientY);
        select(part);
        return parent.postMessage({ rz: "point", what: part ? describe(part) : "" }, "*");
      }
      var el = document.elementFromPoint(e.clientX, e.clientY);
      if (!el || el === document.documentElement || el === document.body) return;
      var link = el.closest("a,button");
      if (link) return choose(link);
      // A word in bold or in colour belongs to its sentence.
      while (el.tagName !== "IMG" && el.parentElement && el.parentElement !== document.body && getComputedStyle(el).display === "inline" && own(el.parentElement)) el = el.parentElement;
      choose(el);
    },
    true
  );
  window.addEventListener("submit", function (e) { if (tool !== "none") e.preventDefault(); }, true);

  // The builder's keyboard shortcuts keep working while the website has the keyboard.
  window.addEventListener("keydown", function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey || e.repeat) return;
    if (e.target && e.target.closest && e.target.closest("input, textarea, select, [contenteditable='true']")) return;
    var key = String(e.key).toLowerCase();
    if (key.length === 1 || key === "escape") parent.postMessage({ rz: "key", key: key }, "*");
  }, true);

  var over = null;
  window.addEventListener("mousemove", function (e) {
    if (tool === "none") return;
    var under = editing() ? document.elementFromPoint(e.clientX, e.clientY) : null;
    var el = editing() ? (under && under !== document.body && under !== document.documentElement ? under : null) : tool === "draw" ? null : pointed(e.clientX, e.clientY);
    if (el === over) return;
    if (over) over.removeAttribute("data-rz-on");
    over = el;
    if (over) over.setAttribute("data-rz-on", "");
  });

  window.addEventListener("message", function (e) {
    var data = e.data;
    if (e.source !== parent || !data) return;
    if (data.rz === "tool") {
      hold(data.tool);
      if (typeof data.y === "number") window.scrollTo({ top: data.y, behavior: "instant" });
      if (typeof data.sel === "number") choose(document.querySelector('[data-rz-el^="' + data.sel + ':"]'));
      return;
    }
    if (data.rz === "paint") return paint(data);
    if (data.rz === "wear" && data.sheets) return wear(data.sheets);
    if (data.rz === "clear") {
      chosen = null;
      return select(null);
    }
    if (data.rz === "up" && chosen) return choose(data.to === "section" ? chosen.closest("[data-rz-sec]") : chosen.parentElement);
    if (data.rz === "area" && data.box) return parent.postMessage({ rz: "area", what: inside(data.box) }, "*");
  });
})();
