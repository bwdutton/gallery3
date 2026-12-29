/**
 * Slideshow module: a full-window slideshow of an album's photos.
 * One large photo, a strip of thumbnails, previous/next, and a slideshow that starts by itself
 * (unless the visitor's system asks for reduced motion).  Movies play in place (if the visitor may
 * see the file); the slideshow moves on when one ends.
 * Keys: left/right arrow, Home/End, space to start or pause, Esc to close. Swipe on phones.
 * The address ends in #n for photo n, so a link can open a given photo.
 * Delay, order and "larger" are remembered in the browser (localStorage).
 */
(function() {
  "use strict";

  function init() {
    var cfg = window.G_SLIDESHOW, items = cfg && cfg.items;
    if (!items || !items.length || !document.getElementById("g-slideshow")) {
      return;
    }

    var $ = function(id) { return document.getElementById(id); };
    var el = {
      img: $("g-slideshow-img"), link: $("g-slideshow-link"), movie: $("g-slideshow-movie"),
      title: $("g-slideshow-title"), desc: $("g-slideshow-desc"), count: $("g-slideshow-count"),
      details: $("g-slideshow-details"), size: $("g-slideshow-size"), play: $("g-slideshow-play"),
      prev: $("g-slideshow-prev"), next: $("g-slideshow-next"),
      prevArea: $("g-slideshow-prev-area"), nextArea: $("g-slideshow-next-area"),
      delay: $("g-slideshow-delay"), order: $("g-slideshow-order"),
      thumbs: $("g-slideshow-thumbs"), stage: $("g-slideshow-stage"), close: $("g-slideshow-close"),
      root: $("g-slideshow"), video: $("g-slideshow-video")
    };

    var state = {
      index: -1,
      playing: false,
      timer: null,
      delay: 5,         // seconds per photo
      order: 1,         // 1 forward, -1 backward, 0 random
      random: [],       // shuffled indexes for random order
      large: false,     // show the full-size image (fitted) instead of the resize
      loadToken: 0
    };

    // ---- remembered settings ----
    function load(key, fallback) {
      try {
        var v = window.localStorage.getItem("g3slideshow." + key);
        return v === null ? fallback : v;
      } catch (e) { return fallback; }
    }
    function save(key, value) {
      try { window.localStorage.setItem("g3slideshow." + key, String(value)); } catch (e) { }
    }

    function stillMotion() {
      return !!(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
    }

    // ---- the thumbnail strip: links to each item's own page ----
    var thumbLinks = [];
    (function() {
      var fragment = document.createDocumentFragment();
      for (var i = 0; i < items.length; i++) {
        var a = document.createElement("a"), im = document.createElement("img");
        a.href = items[i].u;
        a.title = items[i].t;
        a.className = "g-slideshow-thumb" + (items[i].m ? " g-slideshow-movie" : "");
        a.setAttribute("data-i", i);
        a.setAttribute("role", "listitem");
        im.src = items[i].th[0];
        im.width = items[i].th[1];
        im.height = items[i].th[2];
        im.alt = items[i].t;
        if (i >= 20) { im.setAttribute("loading", "lazy"); }
        a.appendChild(im);
        fragment.appendChild(a);
        thumbLinks.push(a);
      }
      el.thumbs.appendChild(fragment);
    })();

    // ---- order ----
    function shuffle(startAt) {
      var a = [], i, j, t;
      for (i = 0; i < items.length; i++) { if (i !== startAt) { a.push(i); } }
      for (i = a.length - 1; i > 0; i--) {
        j = Math.floor(Math.random() * (i + 1));
        t = a[i]; a[i] = a[j]; a[j] = t;
      }
      a.unshift(startAt);
      state.random = a;
    }
    // The next index in slideshow order, or -1 at the end.
    function slideNext(from) {
      if (state.order === 0) {
        var p = state.random.indexOf(from);
        return (p >= 0 && p + 1 < state.random.length) ? state.random[p + 1] : -1;
      }
      var j = from + state.order;
      return (j >= 0 && j < items.length) ? j : -1;
    }

    // ---- showing a photo ----
    function source(item) {
      if (state.large && item.f && item.f[1] > item.r[1]) {
        return item.f;
      }
      return item.r;
    }

    // As large as the window allows, but a small picture is enlarged at most 1.6 times.
    function fit() {
      var w = el.img.naturalWidth, h = el.img.naturalHeight, box = el.link;
      if (!w || !h || !box.clientWidth || !box.clientHeight) { return; }
      var s = Math.min(1.6, box.clientWidth / w, box.clientHeight / h);
      el.img.style.width = Math.round(w * s) + "px";
      el.img.style.height = Math.round(h * s) + "px";
    }

    function preload(i) {
      if (i >= 0 && i < items.length) {
        var im = new Image();
        im.src = source(items[i])[0];
      }
    }

    function centreThumb(i) {
      var a = thumbLinks[i];
      if (!a) { return; }
      var strip = el.thumbs;
      var target = a.offsetLeft - (strip.clientWidth - a.offsetWidth) / 2;
      if (typeof strip.scrollTo === "function") {
        strip.scrollTo({ left: Math.max(0, target), behavior: stillMotion() ? "auto" : "smooth" });
      } else {
        strip.scrollLeft = Math.max(0, target);
      }
    }

    function show(i) {
      if (i < 0 || i >= items.length) { return; }
      var item = items[i], src = source(item), token = ++state.loadToken;
      var prevIndex = state.index;
      state.index = i;

      // The last photo's timer goes now: this one starts its own once it has loaded.
      clearTimeout(state.timer);
      stopVideo();
      el.root.className = item.v ? "g-slideshow-video-shown" : "";
      el.link.className = item.v ? "g-slideshow-hidden" : "";
      el.video.className = item.v ? "" : "g-slideshow-hidden";
      if (item.v) {
        el.video.poster = item.r[0];
        el.video.src = item.v[0];
        if (state.playing) { playVideo(); }
      } else {
        el.img.className = "g-slideshow-loading";
        el.img.onload = function() {
          if (token !== state.loadToken) { return; }
          fit();
          el.img.className = "";
          schedule();
        };
        el.img.onerror = el.img.onload;
        el.img.src = src[0];
        el.img.alt = item.t;
        if (el.img.complete && el.img.naturalWidth) {
          el.img.onload();       // already loaded (the page's first photo, or from the cache)
        }
      }

      el.link.href = item.u;
      el.details.href = item.u;
      // Close goes back to the album page that holds this photo.
      el.close.href = cfg.albumUrl + (cfg.albumUrl.indexOf("?") < 0 ? "?" : "&") + "show=" + item.id;
      el.title.textContent = item.t;
      el.desc.innerHTML = item.d;              // purified by Gallery (helpers/slideshow.php)
      el.desc.style.display = item.d ? "" : "none";
      el.movie.className = item.m && !item.v ? "" : "g-slideshow-hidden";
      el.count.textContent = cfg.msgOf.split("{n}").join(i + 1).split("{count}").join(items.length);

      var canLarger = !!(item.f && item.f[1] > item.r[1]);
      el.size.className = canLarger ? "" : "g-slideshow-hidden";

      var atStart = i === 0, atEnd = i === items.length - 1;
      el.prev.disabled = el.prevArea.disabled = atStart;
      el.next.disabled = el.nextArea.disabled = atEnd;

      if (thumbLinks[prevIndex]) {
        thumbLinks[prevIndex].className = thumbLinks[prevIndex].className.replace(/ ?g-slideshow-current/g, "");
        thumbLinks[prevIndex].removeAttribute("aria-current");
      }
      thumbLinks[i].className += " g-slideshow-current";
      thumbLinks[i].setAttribute("aria-current", "true");
      centreThumb(i);

      if (window.history && history.replaceState) {
        history.replaceState(null, "", "#" + (i + 1));
      }
      preload(state.playing ? slideNext(i) : i + 1);
    }

    // ---- movies ----
    function stopVideo() {
      if (el.video.getAttribute("src")) {
        el.video.pause();
        el.video.removeAttribute("src");
        el.video.load();
      }
    }

    // Play the movie on the stage.  Browsers may refuse sound without a click on this page: then
    // it plays muted, and the visitor can turn the sound on in its controls.
    function playVideo() {
      var p = el.video.play();
      if (p && p.catch) {
        p.catch(function() {
          if (!el.video.getAttribute("src") || el.video.muted) { return; }
          el.video.muted = true;
          var q = el.video.play();
          if (q && q.catch) { q.catch(function() { }); }
        });
      }
    }

    // ---- slideshow ----
    function advance() {
      var n = slideNext(state.index);
      if (n < 0) {
        setPlaying(false);     // stop at the end
      } else {
        show(n);
      }
    }

    // The next photo after the delay.  A movie instead moves on when it ends.
    function schedule() {
      clearTimeout(state.timer);
      if (!state.playing || items[state.index].v) { return; }
      state.timer = setTimeout(advance, state.delay * 1000);
    }

    function setPlaying(on) {
      state.playing = on;
      el.play.innerHTML = on ? "&#10074;&#10074;" : "&#9654;";
      el.play.title = el.play.getAttribute(on ? "data-pause" : "data-play");
      if (on) {
        if (state.order === 0) { shuffle(state.index); }
        if (slideNext(state.index) < 0 && !(items[state.index].v && !el.video.ended)) {
          // At the end: start again from the beginning (or the end, going backward).
          show(state.order < 0 ? items.length - 1 : (state.order === 0 ? state.random[0] : 0));
          return;
        }
        if (items[state.index].v) {
          if (el.video.ended) { advance(); } else { playVideo(); }
          return;
        }
        schedule();
      } else {
        clearTimeout(state.timer);
      }
    }

    function step(dir) {
      var n = state.index + dir;
      if (n >= 0 && n < items.length) {
        show(n);
      }
    }

    // ---- events ----
    function on(node, type, fn) { if (node) { node.addEventListener(type, fn, false); } }

    on(el.prev, "click", function() { step(-1); });
    on(el.next, "click", function() { step(1); });
    // A swipe that ends over one of these must not step a second time.
    on(el.prevArea, "click", function() { if (!swipe.moved) { step(-1); } });
    on(el.nextArea, "click", function() { if (!swipe.moved) { step(1); } });
    on(el.video, "ended", function() { if (state.playing) { advance(); } });
    on(el.video, "error", function() {
      // A movie that can't play doesn't stop the slideshow.
      if (state.playing && el.video.getAttribute("src")) {
        clearTimeout(state.timer);
        state.timer = setTimeout(advance, state.delay * 1000);
      }
    });
    on(el.play, "click", function() { setPlaying(!state.playing); });

    on(el.delay, "change", function() {
      state.delay = parseInt(el.delay.value, 10) || 5;
      save("delay", state.delay);
      schedule();
    });
    on(el.order, "change", function() {
      state.order = parseInt(el.order.value, 10);
      save("order", state.order);
      if (state.order === 0) { shuffle(state.index); }
      schedule();
    });
    on(el.size, "click", function() {
      state.large = !state.large;
      save("large", state.large ? 1 : 0);
      el.size.title = el.size.getAttribute(state.large ? "data-fit" : "data-full");
      show(state.index);
    });

    // The photo itself: a click shows the next one; for a movie it opens the movie's page.
    on(el.link, "click", function(e) {
      if (items[state.index].m) { return; }
      e.preventDefault();
      if (swipe.moved) { return; }
      step(1);
    });

    // Thumbnails: show that photo here (the link still works with a middle click).
    on(el.thumbs, "click", function(e) {
      if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
      var a = e.target;
      while (a && a !== el.thumbs && a.tagName !== "A") { a = a.parentNode; }
      if (a && a.getAttribute("data-i") !== null) {
        e.preventDefault();
        show(parseInt(a.getAttribute("data-i"), 10));
      }
    });

    on(document, "keydown", function(e) {
      var t = e.target && e.target.tagName;
      if (e.ctrlKey || e.altKey || e.metaKey || t === "INPUT" || t === "SELECT" || t === "TEXTAREA") {
        return;
      }
      var key = e.key || e.keyCode;
      if (t === "VIDEO" && key !== "Escape" && key !== "Esc" && key !== 27) {
        return;                  // the movie's own keys: space to pause, arrows to seek
      }
      switch (key) {
        case "ArrowLeft": case 37: step(-1); break;
        case "ArrowRight": case 39: step(1); break;
        case "Home": case 36: show(0); break;
        case "End": case 35: show(items.length - 1); break;
        case " ": case "Spacebar": case 32: setPlaying(!state.playing); break;
        case "Escape": case "Esc": case 27: window.location.href = el.close.href; break;
        default: return;
      }
      e.preventDefault();
    });

    // Swipe left or right on the photo.
    var swipe = { x: 0, y: 0, moved: false };
    on(el.stage, "touchstart", function(e) {
      var p = e.touches[0];
      swipe.x = p.clientX; swipe.y = p.clientY; swipe.moved = false;
    });
    on(el.stage, "touchend", function(e) {
      var p = e.changedTouches[0], dx = p.clientX - swipe.x, dy = p.clientY - swipe.y;
      if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) {
        swipe.moved = true;
        step(dx < 0 ? 1 : -1);
        setTimeout(function() { swipe.moved = false; }, 400);
      }
    });

    // Refit when the stage changes size: the window, turning a phone, full screen, or the bar
    // growing with a longer caption.
    on(window, "resize", fit);
    on(window, "orientationchange", fit);
    on(document, "fullscreenchange", fit);
    if (window.ResizeObserver) {
      new ResizeObserver(function() { fit(); }).observe(el.link);
    }

    on(window, "hashchange", function() {
      var n = parseInt(window.location.hash.substring(1), 10);
      if (n >= 1 && n <= items.length && n - 1 !== state.index) { show(n - 1); }
    });

    // ---- start ----
    state.delay = parseInt(load("delay", 5), 10) || 5;
    state.order = parseInt(load("order", 1), 10);
    if (state.order !== -1 && state.order !== 0) { state.order = 1; }
    state.large = load("large", "0") === "1";
    el.delay.value = String(state.delay);
    if (el.delay.value !== String(state.delay)) { el.delay.value = "5"; state.delay = 5; }
    el.order.value = String(state.order);
    if (state.large) { el.size.title = el.size.getAttribute("data-fit"); }

    // Start at #n, or at the photo the slideshow was opened from.
    var start = cfg.start || 0, hash = parseInt(window.location.hash.substring(1), 10);
    if (hash >= 1 && hash <= items.length) {
      start = hash - 1;
    }

    show(start);
    // Start playing, except for visitors whose system asks for reduced motion, or at the last
    // photo (which would jump straight back to the first).
    setPlaying(!stillMotion() && !(state.order !== 0 && slideNext(start) < 0));
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init, false);
  } else {
    init();
  }
})();
