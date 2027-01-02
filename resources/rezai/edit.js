/* Only in the builder's edit view: tapping a word or picture tells the builder which one it was. */
(function () {
  // Which tool is in the hand: "text" changes words here; "select" and "comment" point at parts; "draw" marks an area.
  var tool = new URLSearchParams(location.search).get("tool") || "text";
  var selected = null;
  var style = document.createElement("style");
  style.textContent =
    "*{cursor:pointer!important}[data-rz-on]{outline:2px dashed #1dcf9f!important;outline-offset:2px!important}[data-rz-sel]{outline:3px solid #0a7a55!important;outline-offset:2px!important}img[data-rz-on],img[data-rz-sel]{outline-offset:-4px!important}";
  document.head.appendChild(style);
  // Room to scroll the last part of the page above the builder's floating tools.
  style.textContent += "body{padding-bottom:80px!important}";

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

  function start() {
    if (tool !== "text") return;
    // Hidden parts stay in sight here, faded, so they can be shown again.
    var faded = document.createElement("style");
    faded.textContent = "[data-rz-hidden]{display:revert!important;opacity:.3!important}html{padding-bottom:96px!important}";
    document.head.appendChild(faded);
    var query = new URLSearchParams(location.search);
    if (query.get("y")) window.scrollTo({ top: Number(query.get("y")), behavior: "instant" });
    if (query.get("sel")) choose(document.querySelector('[data-rz-el^="' + Number(query.get("sel")) + ':"]'));
  }
  if (document.readyState === "complete") start();
  else window.addEventListener("load", start);

  window.addEventListener(
    "click",
    function (e) {
      e.preventDefault();
      e.stopImmediatePropagation();
      if (tool !== "text") {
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
  window.addEventListener("submit", function (e) { e.preventDefault(); }, true);

  var over = null;
  window.addEventListener("mousemove", function (e) {
    var under = tool === "text" ? document.elementFromPoint(e.clientX, e.clientY) : null;
    var el = tool === "text" ? (under && under !== document.body && under !== document.documentElement ? under : null) : tool === "draw" ? null : pointed(e.clientX, e.clientY);
    if (el === over) return;
    if (over) over.removeAttribute("data-rz-on");
    over = el;
    if (over) over.setAttribute("data-rz-on", "");
  });

  window.addEventListener("message", function (e) {
    var data = e.data;
    if (e.source !== parent || !data) return;
    if (data.rz === "clear") {
      chosen = null;
      return select(null);
    }
    if (data.rz === "up" && chosen) return choose(data.to === "section" ? chosen.closest("[data-rz-sec]") : chosen.parentElement);
    if (data.rz === "area" && data.box) return parent.postMessage({ rz: "area", what: inside(data.box) }, "*");
  });
})();
