function initializeBrieflyAI() {
  const config = window.brieflyAIConfig || {};
  const root = document.getElementById('psg-summarizer-root');
  const btn = document.getElementById('psg-summarize-btn');
  const btnLabel = document.querySelector('#psg-summarize-btn .psg-btn-label');
  const panel = document.getElementById('psg-summary-panel');
  const closeBtn = document.getElementById('psg-close-panel');
  const refreshBtn = document.getElementById('psg-refresh-summary');
  const copyBtn = document.getElementById('psg-copy-summary');
  const statusBox = document.getElementById('psg-summary-status');
  const contentBox = document.getElementById('psg-summary-content');
  const lengthInputs = Array.from(document.querySelectorAll('input[name="psg-summary-length"]'));
  let lastFocusedElement = null;
  let lastSummaryText = '';

  if (!root || !btn || !panel || !contentBox) return;
  if (root.dataset.brieflyaiInitialized === 'true') return;
  root.dataset.brieflyaiInitialized = 'true';

  if (btnLabel) {
    btnLabel.textContent = config.buttonLabel || 'Summarize';
  }

  if (closeBtn) {
    closeBtn.innerHTML = '&times;';
  }

  function setStatus(message) {
    if (statusBox) {
      statusBox.textContent = message || '';
    }
  }

  function setBusy(isBusy) {
    contentBox.setAttribute('aria-busy', isBusy ? 'true' : 'false');
  }

  function openPanel() {
    lastFocusedElement = document.activeElement;
    panel.classList.remove('psg-hidden');
    root.classList.add('psg-panel-open');
    window.setTimeout(function () {
      contentBox.focus({ preventScroll: true });
    }, 0);
  }

  function closePanel() {
    panel.classList.add('psg-hidden');
    root.classList.remove('psg-panel-open');
    setStatus('');

    if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
      lastFocusedElement.focus({ preventScroll: true });
    }
  }

  function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text || '';
    return div.innerHTML;
  }

  function parseSummary(text) {
    const sections = [];
    let currentSection = null;

    String(text || '').split('\n').forEach(function (line) {
      const trimmed = line.trim();

      if (!trimmed) {
        return;
      }

      if (trimmed.endsWith(':') && trimmed.length < 80) {
        currentSection = {
          title: trimmed.slice(0, -1),
          items: []
        };
        sections.push(currentSection);
        return;
      }

      if (!currentSection) {
        currentSection = {
          title: 'Summary',
          items: []
        };
        sections.push(currentSection);
      }

      currentSection.items.push(trimmed.replace(/^[-*]\s*/, ''));
    });

    return sections;
  }

  function getSelectedLengthValue() {
    const selected = lengthInputs.find(function (input) {
      return input.checked;
    });

    return selected ? selected.value : 'quick';
  }

  function getSelectedLengthLabel() {
    const selected = lengthInputs.find(function (input) {
      return input.checked;
    });

    if (!selected) {
      return `${config.summaryLength || 'Quick'} summary`;
    }

    const pill = selected.closest('.psg-length-option');
    return pill ? pill.innerText.replace(/\s+/g, ' ').trim() : selected.value;
  }

  function getSectionIcon(title) {
    const normalized = title.toLowerCase();

    if (normalized.includes('overview') || normalized.includes('caption')) return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v13a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 18.5v-13zm4 1.5a1 1 0 0 0 0 2h8a1 1 0 1 0 0-2H8zm0 4a1 1 0 0 0 0 2h8a1 1 0 1 0 0-2H8zm0 4a1 1 0 0 0 0 2h5a1 1 0 1 0 0-2H8z"></path></svg>';
    if (normalized.includes('key') || normalized.includes('feature')) return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M12 2.75l2.25 4.56 5.03.73-3.64 3.55.86 5.01L12 14.24 7.5 16.6l.86-5.01-3.64-3.55 5.03-.73L12 2.75z"></path></svg>';
    if (normalized.includes('challenge') || normalized.includes('con')) return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M12 2.5l9.5 17H2.5l9.5-17zm-1 6.25v4.75a1 1 0 1 0 2 0V8.75a1 1 0 1 0-2 0zm1 8.5a1.25 1.25 0 1 0 0-2.5 1.25 1.25 0 0 0 0 2.5z"></path></svg>';
    if (normalized.includes('solution') || normalized.includes('recommendation') || normalized.includes('faq')) return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M10.25 4a6.25 6.25 0 0 1 3.96 11.08c-.85.7-1.46 1.52-1.46 2.42v.5h-2v-.5c0-1.62.94-2.87 1.99-3.74A4.25 4.25 0 1 0 6 10.25a1 1 0 1 1-2 0A6.25 6.25 0 0 1 10.25 4zM9 21a1 1 0 0 1 1-1h4a1 1 0 1 1 0 2h-4a1 1 0 0 1-1-1z"></path></svg>';
    if (normalized.includes('takeaway') || normalized.includes('bottom line')) return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M7 4.5A2.5 2.5 0 0 1 9.5 2h5A2.5 2.5 0 0 1 17 4.5v15a.5.5 0 0 1-.8.4L12 16.75 7.8 19.9a.5.5 0 0 1-.8-.4v-15z"></path></svg>';

    return '<svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M12 2.75l1.54 4.37 4.37 1.54-4.37 1.54L12 14.57l-1.54-4.37-4.37-1.54 4.37-1.54L12 2.75z"></path></svg>';
  }

  function renderSummaryCard(section) {
    const safeTitle = escapeHtml(section.title);
    const items = section.items || [];
    const isListSection = items.length > 1 || /key|challenge|solution|recommendation|feature|pros|cons|faq/i.test(section.title);
    const body = isListSection
      ? `<ul>${items.map(item => `<li>${escapeHtml(item)}</li>`).join('')}</ul>`
      : `<p>${escapeHtml(items.join(' '))}</p>`;
    const cardClass = /takeaway|bottom line/i.test(section.title) ? 'psg-summary-card psg-takeaway' : 'psg-summary-card';
    const icon = getSectionIcon(section.title);

    return `
      <section class="${cardClass}">
        <div class="psg-summary-card-header">
          <span class="psg-summary-icon" aria-hidden="true">${icon}</span>
          <h4>${safeTitle}</h4>
        </div>
        ${body}
      </section>
    `;
  }

  function formatSummary(text, meta) {
    const sections = parseSummary(text);
    const aiNotice = `
      <div class="psg-ai-notice" role="note">
        <strong>AI-generated summary.</strong>
        <span>Please verify important details with the original page before making decisions.</span>
      </div>
    `;

    if (!sections.length) {
      return `
        <div class="psg-summary-shell">
          <section class="psg-summary-card"><p>${escapeHtml(text)}</p></section>
          ${aiNotice}
        </div>
      `;
    }

    return `
      <div class="psg-summary-shell">
        ${sections.map(renderSummaryCard).join('')}
        ${aiNotice}
      </div>
    `;
  }

  function showError(message) {
    lastSummaryText = '';
    if (copyBtn) copyBtn.disabled = true;
    contentBox.innerHTML = `<div class="psg-error-card" role="alert">${escapeHtml(message)}</div>`;
    setStatus('Summary failed.');
  }

  function getNodeText(node) {
    if (!node) return '';

    const clone = node.cloneNode(true);
    const selectorsToSkip = [
      'script',
      'style',
      'noscript',
      'svg',
      'iframe',
      'form',
      'input',
      'button',
      'select',
      'textarea',
      'nav',
      'footer',
      'header',
      'aside',
      '[role="navigation"]',
      '[role="banner"]',
      '[role="contentinfo"]',
      '[role="complementary"]',
      '#psg-summarizer-root',
      '.psg-summarizer-root',
      '.brieflyai-shortcode-summary',
      '.cookie',
      '.cookie-banner',
      '.comments',
      '#comments',
      '.comment-list',
      '.related',
      '.related-posts',
      '.sidebar',
      '.widget',
      '.ad',
      '.ads',
      '.advertisement',
      '.tidio-chat-code'
    ];

    selectorsToSkip.forEach(function (selector) {
      clone.querySelectorAll(selector).forEach(function (child) {
        child.remove();
      });
    });

    clone.querySelectorAll('img').forEach(function (img) {
      const alt = img.getAttribute('alt');
      const title = img.getAttribute('title');
      const replacement = document.createElement('span');
      replacement.textContent = [alt ? `Image alt: ${alt}` : '', title ? `Image title: ${title}` : ''].filter(Boolean).join('. ');
      img.replaceWith(replacement);
    });

    clone.querySelectorAll('figcaption, caption').forEach(function (caption) {
      caption.textContent = `Caption: ${caption.textContent}`;
    });

    return clone.innerText.replace(/\s+/g, ' ').trim();
  }

  function getPageText() {
    const preferredSelectors = [
      'article',
      'main',
      '[role="main"]',
      '.entry-content',
      '.post-content',
      '.page-content',
      '.wp-block-post-content',
      '.site-main',
      '#content'
    ];
    let bestNode = null;
    let bestLength = 0;

    preferredSelectors.forEach(function (selector) {
      document.querySelectorAll(selector).forEach(function (node) {
        const textLength = getNodeText(node).length;

        if (textLength > bestLength) {
          bestNode = node;
          bestLength = textLength;
        }
      });
    });

    const text = bestLength > 250 ? getNodeText(bestNode) : getNodeText(document.body);
    return text.slice(0, 12000);
  }

  function setLoading(forceRefresh) {
    lastSummaryText = '';
    if (copyBtn) copyBtn.disabled = true;
    setBusy(true);
    setStatus(forceRefresh ? 'Regenerating summary.' : 'Loading summary.');
    contentBox.innerHTML = `<div class="psg-loading" role="status">${forceRefresh ? 'Regenerating summary...' : 'Loading summary...'}</div>`;
  }

  function generateSummary(forceRefresh) {
    setLoading(forceRefresh);

    if (!config.ajaxUrl || !config.nonce) {
      setBusy(false);
      showError('BrieflyAI could not connect. Please reload the page and try again.');
      return;
    }

    if (refreshBtn) {
      refreshBtn.disabled = true;
      refreshBtn.textContent = forceRefresh ? 'Working...' : 'Regenerate';
    }

    const formData = new FormData();
    formData.append('action', 'psg_summarize_page');
    formData.append('nonce', config.nonce);
    formData.append('post_id', config.postId || 0);
    formData.append('page_title', config.pageTitle || document.title);
    formData.append('page_url', config.pageUrl || window.location.href);

    if (!config.postId) {
      formData.append('page_text', getPageText());
    }

    formData.append('summary_length', getSelectedLengthValue());
    formData.append('force_refresh', forceRefresh ? '1' : '0');

    fetch(config.ajaxUrl, {
      method: 'POST',
      body: formData
    })
      .then(response => response.json())
      .then(data => {
        if (!data.success) {
          const message = data.data && data.data.message ? data.data.message : 'Unable to summarize this page.';
          showError(message);
          return;
        }

        if (data.data && data.data.pending) {
          const retryAfter = data.data.retryAfter ? Number(data.data.retryAfter) : 3;
          contentBox.innerHTML = `<div class="psg-loading" role="status">${escapeHtml(data.data.message || 'Summary is being prepared. Please wait a moment.')}</div>`;
          setStatus('Summary is still being prepared.');
          window.setTimeout(function () {
            generateSummary(false);
          }, Math.max(1, retryAfter) * 1000);
          return;
        }

        lastSummaryText = data.data.summary || '';
        if (copyBtn) copyBtn.disabled = !lastSummaryText;
        contentBox.innerHTML = formatSummary(lastSummaryText, data.data);
        setStatus(data.data.cached ? 'Cached summary loaded.' : 'New summary generated.');
      })
      .catch(() => {
        showError('Something went wrong while generating the summary.');
      })
      .finally(() => {
        setBusy(false);

        if (refreshBtn) {
          refreshBtn.disabled = false;
          refreshBtn.textContent = 'Regenerate';
        }
      });
  }

  btn.addEventListener('click', function (event) {
    event.preventDefault();
    event.stopPropagation();
    openPanel();
    generateSummary(false);
  }, true);

  lengthInputs.forEach(function (input) {
    input.addEventListener('change', function () {
      if (!input.checked) {
        return;
      }

      openPanel();
      generateSummary(false);
    });
  });

  if (refreshBtn && config.canRefresh) {
    refreshBtn.addEventListener('click', function () {
      openPanel();
      generateSummary(true);
    });
  }

  if (copyBtn) {
    copyBtn.addEventListener('click', function () {
      if (!lastSummaryText) return;

      if (!navigator.clipboard || !navigator.clipboard.writeText) {
        setStatus('Copy is unavailable in this browser. Select the summary text manually.');
        return;
      }

      navigator.clipboard.writeText(lastSummaryText).then(function () {
        setStatus('Summary copied.');
      }).catch(function () {
        setStatus('Copy failed. Select the summary text manually.');
      });
    });
  }

  if (closeBtn) {
    const handleClose = function (e) {
      e.preventDefault();
      e.stopPropagation();
      closePanel();
    };

    closeBtn.addEventListener('click', handleClose);
    closeBtn.addEventListener('pointerup', handleClose);
    closeBtn.addEventListener('touchend', handleClose, { passive: false });
  }

  panel.addEventListener('click', function (e) {
    e.stopPropagation();
  });

  document.addEventListener('click', function (e) {
    if (!panel.contains(e.target) && !btn.contains(e.target)) {
      closePanel();
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      closePanel();
      return;
    }

    if (e.key !== 'Tab' || panel.classList.contains('psg-hidden')) {
      return;
    }

    const focusable = Array.from(panel.querySelectorAll('button:not(:disabled), [href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])'));
    if (!focusable.length) return;

    const first = focusable[0];
    const last = focusable[focusable.length - 1];

    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initializeBrieflyAI, { once: true });
} else {
  initializeBrieflyAI();
}
