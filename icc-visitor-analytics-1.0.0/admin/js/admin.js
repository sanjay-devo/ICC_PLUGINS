(function () {
  'use strict';
  document.addEventListener('click', function (event) {
    var trigger = event.target.closest('.iccva-pages-trigger');
    var modal = document.getElementById('iccva-pages-modal');
    if (trigger && modal) {
      event.preventDefault();
      openModal(modal, trigger.getAttribute('data-session-id'));
      return;
    }
    if (modal && (event.target.classList.contains('iccva-modal-backdrop') || event.target.closest('.iccva-modal-close'))) {
      closeModal(modal);
    }
  });

  document.addEventListener('keydown', function (event) {
    var modal = document.getElementById('iccva-pages-modal');
    if (event.key === 'Escape' && modal && modal.classList.contains('is-open')) closeModal(modal);
  });

  function openModal(modal, sessionId) {
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    document.body.classList.add('iccva-modal-open');
    var content = modal.querySelector('.iccva-modal-content');
    content.innerHTML = '<p class="iccva-modal-loading">Loading pages…</p>';
    var body = new URLSearchParams();
    body.set('action', 'iccva_get_session_pages');
    body.set('nonce', ICCVA_ADMIN.nonce);
    body.set('session_id', sessionId);
    fetch(ICCVA_ADMIN.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString()
    }).then(function (response) {
      return response.json();
    }).then(function (response) {
      if (!response || !response.success || !response.data || !Array.isArray(response.data.pages)) {
        throw new Error(response && response.data && response.data.message ? response.data.message : 'Unable to load pages.');
      }
      renderPages(content, response.data.pages);
    }).catch(function (error) {
      content.textContent = error.message || 'Unable to load pages. Please try again.';
    });
  }

  function renderPages(container, pages) {
    if (!pages.length) {
      container.innerHTML = '<p class="iccva-modal-empty">No page visits found for this session.</p>';
      return;
    }
    var table = document.createElement('table');
    table.className = 'widefat striped iccva-pages-table';
    var thead = document.createElement('thead');
    thead.innerHTML = '<tr><th>#</th><th>Page</th><th>Page title</th><th>Visited at</th></tr>';
    table.appendChild(thead);
    var tbody = document.createElement('tbody');
    pages.forEach(function (page) {
      var tr = document.createElement('tr');
      var number = document.createElement('td');
      number.textContent = page.number;
      var pageCell = document.createElement('td');
      var link = document.createElement('a');
      link.href = page.url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.textContent = page.path || '/';
      pageCell.appendChild(link);
      var title = document.createElement('td');
      title.textContent = page.title || '—';
      var time = document.createElement('td');
      time.textContent = page.visited_at || '—';
      tr.appendChild(number);
      tr.appendChild(pageCell);
      tr.appendChild(title);
      tr.appendChild(time);
      tbody.appendChild(tr);
    });
    table.appendChild(tbody);
    container.replaceChildren(table);
  }

  function closeModal(modal) {
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('iccva-modal-open');
  }
})();
