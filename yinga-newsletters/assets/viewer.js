// Newsletter viewer: draws the PDF with pdf.js (bundled, so nothing goes to a third party) because phones won't
// show a PDF embedded in a page. Pages are drawn as they scroll into view, sized to fit the viewer.
//
// Pages are shown whole by default, as a PDF reader shows them. On small screens, landscape pages can instead be
// split into their two halves (data-split="order"), or split and put in reading order for a folded A4 leaflet
// (data-split="booklet"): St Patrick's prints one sheet folded in two, so PDF page 1 is [back, front] and page 2
// is [inside left, inside right].

const SMALL = 700;
const ZOOMS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3];

for (const viewer of document.querySelectorAll('.ynl-viewer')) {
  setup(viewer).catch((e) => {
    console.error('Newsletter viewer:', e);
    failed(viewer);
  });
}

async function setup(viewer) {
  const base = viewer.dataset.pdfjs;
  const files = JSON.parse(viewer.dataset.files || '[]');
  const pdfjs = await import(base + 'pdf.min.js');
  pdfjs.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.js';

  const pagesEl = viewer.querySelector('.ynl-pages');
  const countEl = viewer.querySelector('.ynl-count');
  const zoomVal = viewer.querySelector('.ynl-zoom-val');
  const state = { doc: null, task: null, file: 0, zoom: 2, items: [], sizes: [], token: 0, opens: 0 };

  async function open(i) {
    state.file = i;
    state.token++; // stops drawing the last file's pages
    const mine = ++state.opens;
    // Closing the last file's loading task frees it and its worker (pdf.js 6 has no destroy() on the document).
    if (state.task) state.task.destroy();
    pagesEl.innerHTML = '<p class="ynl-loading">Loading the newsletter…</p>';
    const task = pdfjs.getDocument({
      url: files[i].url,
      cMapUrl: base + 'cmaps/',
      cMapPacked: true,
      standardFontDataUrl: base + 'standard_fonts/',
      wasmUrl: base + 'wasm/',
      iccUrl: base + 'iccs/',
      isEvalSupported: false,
    });
    state.task = task;
    let doc;
    const sizes = [];
    try {
      doc = await task.promise;
      for (let n = 1; n <= doc.numPages; n++) {
        const vp = (await doc.getPage(n)).getViewport({ scale: 1 });
        sizes.push({ w: vp.width, h: vp.height });
      }
    } catch (e) {
      // Another tab was chosen while this one loaded, which cancels this one: not a failure.
      if (mine !== state.opens) return;
      throw e;
    }
    if (mine !== state.opens) return;
    state.doc = doc;
    state.sizes = sizes;
    layout();
  }

  // What to show, in order: whole pages, or half pages when splitting applies.
  function plan() {
    const split = files[state.file].split ?? viewer.dataset.split;
    const n = state.sizes.length;
    const allWide = state.sizes.every((s) => s.w > s.h * 1.2);
    if (split === 'off' || !allWide || pagesEl.clientWidth >= SMALL) {
      return state.sizes.map((_, i) => ({ page: i + 1, half: null }));
    }
    if (split === 'booklet' && n % 2 === 0) {
      // Sheet k (1-based) of a saddle-stitched booklet with H half pages: its front is [H-2k+2, 2k-1] and its
      // back is [2k, H-2k+1]. Invert that to list the halves in reading order.
      const H = n * 2;
      const reading = [];
      for (let i = 0; i < n; i++) {
        const k = Math.floor(i / 2) + 1;
        const [left, right] = i % 2 === 0 ? [H - 2 * k + 2, 2 * k - 1] : [2 * k, H - 2 * k + 1];
        reading[left - 1] = { page: i + 1, half: 'L' };
        reading[right - 1] = { page: i + 1, half: 'R' };
      }
      return reading;
    }
    return state.sizes.flatMap((_, i) => [{ page: i + 1, half: 'L' }, { page: i + 1, half: 'R' }]);
  }

  let observer;
  function layout() {
    const token = ++state.token;
    if (observer) observer.disconnect();
    state.items = plan();
    pagesEl.innerHTML = '';
    const styles = getComputedStyle(pagesEl);
    const avail = pagesEl.clientWidth - parseFloat(styles.paddingLeft) - parseFloat(styles.paddingRight);
    const zoom = ZOOMS[state.zoom];
    zoomVal.textContent = Math.round(zoom * 100) + '%';

    observer = new IntersectionObserver((entries) => {
      for (const e of entries) {
        if (e.isIntersecting && !e.target.dataset.drawn) {
          e.target.dataset.drawn = '1';
          draw(e.target, token).catch((err) => console.error('Newsletter page:', err));
        }
      }
      showCount();
    }, { root: null, rootMargin: '600px 0px' });

    state.items.forEach((item, i) => {
      const s = state.sizes[item.page - 1];
      const w = item.half ? s.w / 2 : s.w;
      const cssW = Math.floor(avail * zoom);
      const c = document.createElement('canvas');
      c.style.width = cssW + 'px';
      c.style.height = Math.round((cssW * s.h) / w) + 'px';
      c.dataset.i = String(i);
      c.setAttribute('role', 'img');
      c.setAttribute('aria-label', 'Newsletter page ' + (i + 1));
      pagesEl.appendChild(c);
      observer.observe(c);
    });
    showCount();
  }

  async function draw(canvas, token) {
    const item = state.items[Number(canvas.dataset.i)];
    const page = await state.doc.getPage(item.page);
    const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
    const cssW = parseFloat(canvas.style.width);
    const s = state.sizes[item.page - 1];
    const scale = ((item.half ? cssW * 2 : cssW) / s.w) * dpr;
    const vp = page.getViewport({ scale });
    const full = item.half ? document.createElement('canvas') : canvas;
    full.width = Math.floor(vp.width);
    full.height = Math.floor(vp.height);
    await page.render({ canvas: full, viewport: vp }).promise;
    if (token !== state.token) return;
    if (item.half) {
      const hw = Math.floor(full.width / 2);
      canvas.width = hw;
      canvas.height = full.height;
      canvas.getContext('2d').drawImage(full, item.half === 'L' ? 0 : full.width - hw, 0, hw, full.height, 0, 0, hw, full.height);
      full.width = full.height = 0; // free the offscreen bitmap now, which matters on phones
    }
  }

  // "Page 2 of 4": the page nearest the top of the screen.
  function showCount() {
    const canvases = [...pagesEl.querySelectorAll('canvas')];
    if (!canvases.length) return;
    let current = 0;
    for (const c of canvases) {
      if (c.getBoundingClientRect().top < window.innerHeight / 2) current = Number(c.dataset.i);
    }
    countEl.textContent = `Page ${current + 1} of ${canvases.length}`;
  }
  window.addEventListener('scroll', showCount, { passive: true });
  viewer.addEventListener('scroll', showCount, { passive: true });

  viewer.querySelector('.ynl-zoom-in').addEventListener('click', () => {
    if (state.zoom < ZOOMS.length - 1) { state.zoom++; layout(); }
  });
  viewer.querySelector('.ynl-zoom-out').addEventListener('click', () => {
    if (state.zoom > 0) { state.zoom--; layout(); }
  });

  // Full screen where the browser allows it for a page element; iPhones don't, so they get the PDF itself.
  viewer.querySelector('.ynl-full').addEventListener('click', () => {
    if (document.fullscreenElement) {
      document.exitFullscreen();
    } else if (viewer.requestFullscreen && document.fullscreenEnabled) {
      viewer.requestFullscreen();
    } else {
      window.open(files[state.file].url, '_blank', 'noopener');
    }
  });
  // The toolbar sticks just under whatever the theme keeps fixed at the top of the screen (a navbar, the admin
  // bar), measured as the page scrolls: some headers only become fixed part way down, some only on big screens.
  let topQueued = false;
  function stickBelowHeader() {
    topQueued = false;
    // Bars can stack (the admin bar, then the navbar under it), so look again just below each one found.
    let bottom = 0;
    for (let probe = 0; probe < 4; probe++) {
      let next = bottom;
      for (const x of [8, window.innerWidth / 2, window.innerWidth - 8]) {
        for (const el of document.elementsFromPoint(x, bottom + 2)) {
          if (viewer.contains(el)) continue;
          for (let e = el; e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
            const pos = getComputedStyle(e).position;
            if (pos === 'fixed' || pos === 'sticky') {
              const r = e.getBoundingClientRect();
              if (r.top <= bottom + 2 && r.bottom < window.innerHeight / 3) next = Math.max(next, r.bottom);
              break;
            }
          }
        }
      }
      if (next <= bottom) break;
      bottom = next;
    }
    viewer.style.setProperty('--ynl-top', Math.round(bottom) + 'px');
  }
  const queueTop = () => { if (!topQueued) { topQueued = true; requestAnimationFrame(stickBelowHeader); } };
  window.addEventListener('scroll', queueTop, { passive: true });
  window.addEventListener('resize', queueTop);
  stickBelowHeader();

  const fullBtn = viewer.querySelector('.ynl-full');
  document.addEventListener('fullscreenchange', () => {
    fullBtn.setAttribute('aria-label', document.fullscreenElement === viewer ? 'Exit full screen' : 'Full screen');
    layout();
  });

  for (const tab of viewer.querySelectorAll('.ynl-tab')) {
    tab.addEventListener('click', () => {
      for (const t of viewer.querySelectorAll('.ynl-tab')) t.setAttribute('aria-selected', String(t === tab));
      open(Number(tab.dataset.i)).catch((e) => { console.error('Newsletter viewer:', e); failed(viewer); });
    });
  }

  let width = pagesEl.clientWidth;
  let timer;
  window.addEventListener('resize', () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
      // Phones fire resize when the address bar hides; only a real width change needs a redraw.
      if (pagesEl.clientWidth !== width) { width = pagesEl.clientWidth; layout(); }
    }, 200);
  });

  await open(0);
}

function failed(viewer) {
  const files = JSON.parse(viewer.dataset.files || '[]');
  const el = viewer.querySelector('.ynl-pages');
  el.innerHTML = '';
  const p = document.createElement('p');
  p.className = 'ynl-loading';
  p.textContent = 'The newsletter couldn\'t be shown here. ';
  for (const f of files) {
    const a = document.createElement('a');
    a.href = f.url;
    a.textContent = files.length > 1 ? 'Open ' + f.label : 'Open the PDF';
    p.append(a, ' ');
  }
  el.appendChild(p);
}
