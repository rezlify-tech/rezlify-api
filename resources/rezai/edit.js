/* Only in the builder's edit view: tapping a word or picture tells the builder which one it was. */
(function () {
  var selected = null;
  var style = document.createElement("style");
  style.textContent =
    "*{cursor:pointer!important}[data-rz-on]{outline:2px dashed #1dcf9f!important;outline-offset:2px!important}[data-rz-sel]{outline:3px solid #0a7a55!important;outline-offset:2px!important}img[data-rz-on],img[data-rz-sel]{outline-offset:-4px!important}";
  document.head.appendChild(style);

  function number(node) {
    var before = node.previousSibling;
    return node.nodeType === 3 && before && before.nodeType === 8 && /^rzt:\d+$/.test(before.data) ? Number(before.data.slice(4)) : null;
  }

  function under(node, x, y) {
    var range = document.createRange();
    range.selectNodeContents(node);
    return Array.prototype.some.call(range.getClientRects(), function (r) {
      return x >= r.left - 4 && x <= r.right + 4 && y >= r.top - 4 && y <= r.bottom + 4;
    });
  }

  function find(x, y) {
    var stack = document.elementsFromPoint(x, y);
    for (var i = 0; i < stack.length; i++) {
      var el = stack[i];
      if (el.hasAttribute("data-rz-img")) return { el: el, img: Number(el.getAttribute("data-rz-img")) };
      for (var child = el.firstChild; child; child = child.nextSibling) {
        if (number(child) !== null && under(child, x, y)) return { el: el, node: child, text: number(child) };
      }
    }
    // The padding of a button: its only words are what was meant.
    var top = stack[0];
    if (!top) return null;
    var walker = document.createTreeWalker(top, NodeFilter.SHOW_TEXT);
    var only = null;
    for (var node = walker.nextNode(); node; node = walker.nextNode()) {
      if (number(node) === null) continue;
      if (only) return null;
      only = node;
    }
    return only ? { el: only.parentElement, node: only, text: number(only) } : null;
  }

  function select(el) {
    if (selected) selected.removeAttribute("data-rz-sel");
    selected = el;
    if (el) el.setAttribute("data-rz-sel", "");
  }

  window.addEventListener(
    "click",
    function (e) {
      e.preventDefault();
      e.stopImmediatePropagation();
      var hit = find(e.clientX, e.clientY);
      select(hit && hit.el);
      if (!hit) return parent.postMessage({ rz: "miss" }, "*");
      if (hit.img !== undefined) return parent.postMessage({ rz: "pick", kind: "image", index: hit.img, was: hit.el.getAttribute("src") }, "*");
      parent.postMessage({ rz: "pick", kind: "text", index: hit.text, was: hit.node.textContent.replace(/\s+/g, " ").trim() }, "*");
    },
    true
  );
  window.addEventListener("submit", function (e) { e.preventDefault(); }, true);

  var over = null;
  window.addEventListener("mousemove", function (e) {
    var hit = find(e.clientX, e.clientY);
    var el = hit ? hit.el : null;
    if (el === over) return;
    if (over) over.removeAttribute("data-rz-on");
    over = el;
    if (over) over.setAttribute("data-rz-on", "");
  });

  // The builder saved the change: show it without loading the page again.
  window.addEventListener("message", function (e) {
    var data = e.data;
    if (e.source !== parent || !data) return;
    if (data.rz === "clear") return select(null);
    if (data.rz !== "set") return;
    if (data.kind === "image") {
      var img = document.querySelector('[data-rz-img="' + Number(data.index) + '"]');
      if (!img) return;
      img.removeAttribute("srcset");
      if (img.parentElement.tagName === "PICTURE") img.parentElement.querySelectorAll("source").forEach(function (s) { s.remove(); });
      img.setAttribute("src", data.value);
    } else {
      var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
      for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        if (number(node) === Number(data.index)) {
          var pad = node.textContent.match(/^(\s*)[\s\S]*?(\s*)$/);
          node.textContent = pad[1] + data.value + pad[2];
          break;
        }
      }
    }
    select(null);
  });
})();
