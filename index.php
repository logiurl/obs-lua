<?php
// index.php - Movies Indexing System UI
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Movies Indexer</title>
  <link href="https://bootswatch.com/5/brite/bootstrap.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/izitoast/1.4.0/css/iziToast.min.css" rel="stylesheet">
  <style>
    :root { --card-min-width: 220px; }
    body { background: #0f0f12; }
    .brand-gradient { background: linear-gradient(90deg, #2d2f38, #1b1d24); }
    .search-wrap { position: sticky; top: 0; z-index: 1040; }
    .card-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(var(--card-min-width), 1fr)); gap: 1rem; }
    .result-card { background: #1c1f26; border: 1px solid #2b2e38; }
    .result-card img { width: 100%; height: 320px; object-fit: cover; }
    .badge-soft { background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.08); }
    .poster-imdb { max-width: 240px; border-radius: .5rem; border: 1px solid #2b2e38; }
    .link-chip { margin: .25rem; }
    .hidden { display: none !important; }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark brand-gradient mb-3">
    <div class="container-fluid">
      <a class="navbar-brand" href="#"><i class="fa-solid fa-film me-2"></i>Movies Indexer</a>
      <div class="d-flex align-items-center ms-auto">
        <button id="resolveBtn" class="btn btn-success btn-sm" title="Resolve base site">
          <i class="fa-solid fa-compass"></i> Resolve
        </button>
      </div>
    </div>
  </nav>

  <div class="search-wrap brand-gradient py-3">
    <div class="container">
      <div class="row g-2 align-items-center">
        <div class="col-12 col-md-6">
          <div class="input-group">
            <span class="input-group-text bg-dark text-white border-0"><i class="fa-solid fa-magnifying-glass"></i></span>
            <input type="text" id="query" class="form-control bg-dark text-white border-0" placeholder="Search movies or webseries (e.g., marvel)">
          </div>
        </div>
        <div class="col-12 col-md-3">
          <button id="searchBtn" class="btn btn-primary w-100"><i class="fa-solid fa-search me-2"></i>Search</button>
        </div>
        <div class="col-12 col-md-3 text-md-end text-white-50 small">
          <span id="resolvedInfo">Base: <em>not resolved</em></span>
        </div>
      </div>
    </div>
  </div>

  <main class="container my-4">
    <div id="resultsHeader" class="d-flex justify-content-between align-items-center mb-2 hidden">
      <h5 class="m-0 text-white-50">Results</h5>
      <div>
        <button id="loadMoreBtn" class="btn btn-outline-light btn-sm hidden"><i class="fa-solid fa-arrow-down"></i> Load More</button>
      </div>
    </div>

    <div id="results" class="card-grid"></div>

    <div id="emptyState" class="text-center text-white-50 my-5">
      <i class="fa-solid fa-clapperboard fa-3x mb-3"></i>
      <p>Search for a movie or series to begin.</p>
    </div>
  </main>

  <!-- Details Modal -->
  <div class="modal fade" id="detailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
      <div class="modal-content bg-dark text-white">
        <div class="modal-header border-secondary">
          <h5 class="modal-title"><i class="fa-solid fa-circle-info me-2"></i><span id="detailsTitle">Details</span></h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="row g-4">
            <div class="col-12 col-md-3 text-center">
              <img id="posterImdb" class="poster-imdb" src="" alt="Poster">
            </div>
            <div class="col-12 col-md-9">
              <div id="groupsContainer"></div>
            </div>
          </div>
        </div>
        <div class="modal-footer border-secondary">
          <button class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>

  <script src="https://cdnjs.cloudflare.com/ajax/libs/izitoast/1.4.0/js/iziToast.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    const state = {
      baseUrl: null,
      query: '',
      page: 1,
      nextPage: null,
      lastResults: []
    };

    function toastSuccess(message) { iziToast.success({ title: 'OK', message, position: 'bottomRight' }); }
    function toastError(message) { iziToast.error({ title: 'Error', message, position: 'bottomRight' }); }
    function toastInfo(message) { iziToast.info({ title: 'Info', message, position: 'bottomRight' }); }

    async function resolveBaseSite() {
      try {
        document.getElementById('resolveBtn').disabled = true;
        document.getElementById('resolvedInfo').innerHTML = 'Resolving… (6s timer)';
        const res = await fetch('api.php?action=resolveBase');
        const data = await res.json();
        if (data.status !== 'ok') throw new Error(data.message || 'Failed to resolve');
        state.baseUrl = data.baseUrl;
        document.getElementById('resolvedInfo').innerHTML = 'Base: <code>' + state.baseUrl + '</code>';
        toastSuccess('Resolved base to ' + state.baseUrl);
      } catch (e) {
        toastError(e.message);
      } finally {
        document.getElementById('resolveBtn').disabled = false;
      }
    }

    function renderResults(results, append=false) {
      const resultsEl = document.getElementById('results');
      const headerEl = document.getElementById('resultsHeader');
      const emptyEl = document.getElementById('emptyState');
      headerEl.classList.remove('hidden');
      emptyEl.classList.add('hidden');
      if (!append) resultsEl.innerHTML = '';
      results.forEach(item => {
        const card = document.createElement('div');
        card.className = 'card result-card';
        card.innerHTML = `
          <img src="${item.image || ''}" alt="${item.title || ''}">
          <div class="card-body">
            <h6 class="card-title">${item.title || ''}</h6>
            <div class="d-flex gap-2">
              <a class="btn btn-sm btn-outline-light" href="${item.url}" target="_blank"><i class="fa-solid fa-up-right-from-square"></i></a>
              <button class="btn btn-sm btn-primary" data-url="${item.url}"><i class="fa-solid fa-circle-info me-1"></i>Details</button>
            </div>
          </div>`;
        card.querySelector('button').addEventListener('click', () => showDetails(item.url));
        resultsEl.appendChild(card);
      });
      document.getElementById('loadMoreBtn').classList.toggle('hidden', !state.nextPage);
    }

    async function doSearch(page=1) {
      try {
        const q = document.getElementById('query').value.trim();
        if (!q) { toastInfo('Enter a search query'); return; }
        if (!state.baseUrl) { await resolveBaseSite(); }
        if (!state.baseUrl) return;
        state.query = q; state.page = page;
        const url = `api.php?action=search&q=${encodeURIComponent(q)}&page=${page}&base=${encodeURIComponent(state.baseUrl)}`;
        const res = await fetch(url);
        const data = await res.json();
        if (data.status !== 'ok') throw new Error(data.message || 'Search failed');
        state.nextPage = data.nextPage || null;
        renderResults(data.results || [], page > 1);
        toastSuccess(`Found ${data.results?.length || 0} items${state.nextPage? ', more available' : ''}`);
      } catch (e) {
        toastError(e.message);
      }
    }

    function groupsHtml(groups) {
      if (!groups || !groups.length) return '<p class="text-white-50">No groups found.</p>';
      return groups.map(g => {
        const links = (g.links||[]).map(l => `
          <div class="btn-group link-chip" role="group">
            <a class="btn btn-sm btn-outline-light" href="${l.url}" target="_blank" title="Open"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
            <button class="btn btn-sm btn-success" data-extract="${encodeURIComponent(l.url)}" title="Extract"><i class="fa-solid fa-wand-magic-sparkles"></i></button>
            <button class="btn btn-sm btn-secondary" data-copy="${encodeURIComponent(l.url)}" title="Copy"><i class="fa-solid fa-copy"></i></button>
            <a class="btn btn-sm btn-warning" href="${'file download.php'}?url=${encodeURIComponent(l.url)}" title="Download via server"><i class="fa-solid fa-download"></i></a>
          </div>`).join('');
        return `
          <div class="mb-3 p-3 border rounded border-secondary">
            <div class="mb-2"><span class="badge badge-soft">${g.heading || 'Links'}</span></div>
            <div>${links || ''}</div>
          </div>`;
      }).join('');
    }

    async function showDetails(url) {
      try {
        const res = await fetch('api.php?action=details&url=' + encodeURIComponent(url));
        const data = await res.json();
        if (data.status !== 'ok') throw new Error(data.message || 'Failed to load details');
        document.getElementById('detailsTitle').textContent = data.title || 'Details';
        document.getElementById('posterImdb').src = data.posterImdb || '';
        const container = document.getElementById('groupsContainer');
        container.innerHTML = groupsHtml(data.groups);
        container.querySelectorAll('button[data-extract]').forEach(btn => {
          btn.addEventListener('click', async () => {
            const rawUrl = decodeURIComponent(btn.getAttribute('data-extract'));
            await extractLink(rawUrl);
          });
        });
        container.querySelectorAll('button[data-copy]').forEach(btn => {
          btn.addEventListener('click', async () => {
            const rawUrl = decodeURIComponent(btn.getAttribute('data-copy'));
            await navigator.clipboard.writeText(rawUrl);
            toastSuccess('Copied link');
          });
        });
        const modal = new bootstrap.Modal(document.getElementById('detailsModal'));
        modal.show();
      } catch (e) {
        toastError(e.message);
      }
    }

    async function extractLink(url) {
      try {
        toastInfo('Extracting… timers may take ~10s');
        const res = await fetch('api.php?action=extract&url=' + encodeURIComponent(url));
        const data = await res.json();
        if (data.status === 'ok' && data.finalUrl) {
          iziToast.show({
            title: 'Final Link',
            message: `<a href="${data.finalUrl}" target="_blank">Open final link</a>`,
            position: 'bottomRight',
            timeout: 7000,
            buttons: [
              ['<button>Open</button>', function () { window.open(data.finalUrl, '_blank'); }],
              ['<button>Copy</button>', function () { navigator.clipboard.writeText(data.finalUrl); }]
            ]
          });
        } else if (data.redirectNowUrl) {
          toastInfo('Continue in browser to finish verification');
          window.open(data.redirectNowUrl, '_blank');
        } else {
          throw new Error(data.message || 'Extraction failed');
        }
      } catch (e) {
        toastError(e.message);
      }
    }

    document.getElementById('resolveBtn').addEventListener('click', resolveBaseSite);
    document.getElementById('searchBtn').addEventListener('click', () => doSearch(1));
    document.getElementById('query').addEventListener('keydown', (e) => { if (e.key === 'Enter') doSearch(1); });
    document.getElementById('loadMoreBtn').addEventListener('click', () => { if (state.nextPage) doSearch(state.nextPage); });

    // Optional: auto-resolve on load
    resolveBaseSite();
  </script>
</body>
</html>
