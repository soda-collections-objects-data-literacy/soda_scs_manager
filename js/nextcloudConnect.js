/**
 * @file
 * Nextcloud connection UI for SCS Manager.
 *
 * Bearer mode (default when useBearerToken is enabled): checks the user's
 * Keycloak OIDC session against Nextcloud — no browser popup.
 *
 * Login Flow v2 popup (legacy): opens Nextcloud login in a popup when Bearer
 * mode is disabled.
 *
 * @see https://docs.nextcloud.com/server/stable/developer_manual/client_apis/LoginFlow/
 */

(function (Drupal, drupalSettings, once) {
  const STATUS_URL = '/soda-scs-manager/nextcloud/connect/status';
  const STATUS_TIMEOUT_MS = 15000;
  const INIT_URL = '/soda-scs-manager/nextcloud/connect/init';
  const POLL_URL = '/soda-scs-manager/nextcloud/connect/poll';
  const POLL_INTERVAL_MS = 2000;
  const POPUP_WIDTH = 600;
  const POPUP_HEIGHT = 700;

  const TOKEN_URL = '/session/token';
  const RELOAD_GUARD_KEY = 'scsNextcloudConnectReloaded';
  let csrfTokenCache = null;

  function useBearerToken() {
    return Boolean(drupalSettings.sodaScsManager?.nextcloudConnect?.useBearerToken);
  }

  function getSsoFailureMessage() {
    return Drupal.t(
      'Connecting Drive via SSO failed. Please try again. If the problem persists, contact your site administrator.'
    );
  }

  async function getCsrfToken() {
    if (csrfTokenCache) return csrfTokenCache;
    const res = await fetch(TOKEN_URL, { credentials: 'same-origin' });
    if (res.ok) {
      csrfTokenCache = await res.text();
      return csrfTokenCache;
    }
    return '';
  }

  async function fetchWithOptions(url, options = {}) {
    const headers = {
      'Accept': 'application/json',
      ...(options.headers || {}),
    };
    if (options.method === 'POST' || options.method === 'PUT' || options.method === 'PATCH') {
      const token = await getCsrfToken();
      if (token) headers['X-CSRF-Token'] = token;
    }
    if (options.body && typeof options.body === 'string' && options.body.startsWith('{')) {
      headers['Content-Type'] = 'application/json';
    }
    return fetch(url, {
      credentials: 'same-origin',
      ...options,
      headers: { ...headers, ...(options.headers || {}) },
    });
  }

  async function fetchWithTimeout(url, options = {}, timeoutMs = STATUS_TIMEOUT_MS) {
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), timeoutMs);
    try {
      const res = await fetchWithOptions(url, {
        ...options,
        signal: controller.signal,
      });
      clearTimeout(timeoutId);
      return res;
    } catch (e) {
      clearTimeout(timeoutId);
      if (e.name === 'AbortError') {
        const err = new Error(Drupal.t('Request timed out. Nextcloud may be slow or unreachable.'));
        err.aborted = true;
        throw err;
      }
      throw e;
    }
  }

  async function parseJsonResponse(res) {
    const contentType = res.headers.get('Content-Type') || '';
    const isJson = contentType.includes('application/json');
    const text = await res.text();
    if (!isJson) {
      const err = new Error(
        res.ok
          ? Drupal.t('Server returned non-JSON response.')
          : Drupal.t('Server error (HTTP @status). Please ensure you are logged in and try again.', { '@status': res.status })
      );
      err.status = res.status;
      err.text = text;
      throw err;
    }
    if (!text.trim()) {
      throw new Error(Drupal.t('Empty response from server.'));
    }
    try {
      return JSON.parse(text);
    } catch (e) {
      const err = new Error(Drupal.t('Invalid server response. Please try again.'));
      err.original = e;
      err.text = text;
      throw err;
    }
  }

  function showModal(container) {
    const modal = container.querySelector('.scs-manager--nextcloud-connect-modal');
    if (modal) {
      modal.classList.remove('hidden');
      modal.setAttribute('aria-hidden', 'false');
    }
  }

  function hideModal(container) {
    const modal = container.querySelector('.scs-manager--nextcloud-connect-modal');
    if (modal) {
      modal.classList.add('hidden');
      modal.setAttribute('aria-hidden', 'true');
    }
  }

  /**
   * @param {HTMLElement} container
   * @return {NodeListOf<HTMLButtonElement>}
   */
  function getConnectButtons(container) {
    return container.querySelectorAll('.scs-manager--nextcloud-connect-btn');
  }

  function setModalState(container, state, message = '', method = '') {
    const connectBtns = getConnectButtons(container);
    const statusEl = container.querySelector('.scs-manager--nextcloud-connect-status');
    const statusInline = container.querySelector('.scs-manager--nextcloud-connect-status-inline');
    const errorEl = container.querySelector('.scs-manager--nextcloud-connect-error');

    connectBtns.forEach((connectBtn) => {
      connectBtn.disabled = state === 'loading' || state === 'success';
    });
    if (statusEl) {
      statusEl.textContent = message;
      statusEl.classList.toggle('hidden', !message);
      if (state === 'success' && method) {
        statusEl.dataset.status = 'connected';
        statusEl.dataset.method = method;
      } else if (state === 'error') {
        statusEl.dataset.status = 'error';
        statusEl.dataset.method = '';
      } else {
        statusEl.dataset.status = state || '';
        statusEl.dataset.method = method;
      }
    }
    if (statusInline && message) {
      statusInline.textContent = message;
    }
    if (errorEl) {
      errorEl.textContent = state === 'error' ? message : '';
      errorEl.classList.toggle('hidden', state !== 'error');
    }
  }

  function initModalDismiss(container) {
    const dismissBtn = container.querySelector('.scs-manager--nextcloud-connect-dismiss');
    if (dismissBtn) {
      dismissBtn.addEventListener('click', () => hideModal(container));
    }
  }

  async function checkStatusAndShowModal() {
    const container = document.querySelector('.scs-manager--nextcloud-connect-wrapper');
    if (!container) return;
    if (container.classList.contains('scs-manager--nextcloud-connect-inline')) return;

    try {
      const res = await fetchWithTimeout(STATUS_URL);
      const data = await parseJsonResponse(res);
      if (!data.connected) {
        if (useBearerToken()) {
          const message = data.bearer_error
            ? getSsoFailureMessage()
            : Drupal.t('Drive is not connected yet.');
          setModalState(container, 'error', message);
          setConnectButtonsVisible(container, true);
        }
        showModal(container);
      }
    } catch (_) {
      setConnectButtonsVisible(container, true);
      showModal(container);
    }
  }

  function getDisconnectedMessage(data) {
    if (data.login_expired) {
      return Drupal.t('Your login has expired. Please log in again.');
    }
    if (useBearerToken() && data.bearer_error) {
      return getSsoFailureMessage();
    }
    if (useBearerToken()) {
      return Drupal.t('Not connected via SSO');
    }
    return Drupal.t('Not connected');
  }

  function getStatusMessage(data) {
    if (!data.connected) return getDisconnectedMessage(data);
    if (data.method === 'bearer') {
      return Drupal.t('Connected via SSO');
    }
    if (data.method === 'stored') {
      return Drupal.t('Connected via app password');
    }
    return Drupal.t('Connected');
  }

  function getStatusTitle(data) {
    if (!data.connected && useBearerToken() && data.bearer_error) {
      return getSsoFailureMessage();
    }
    if (data.method === 'stored' && data.bearer_error) {
      return getSsoFailureMessage();
    }
    return '';
  }

  /**
   * Shows or removes a "Log in again" link after the status line.
   *
   * The SSO token of the session has expired and could not be renewed:
   * logging in again helps, connecting Drive does not.
   */
  function toggleLoginLink(statusEl, show) {
    const existing = statusEl.parentElement?.querySelector('.scs-manager--nextcloud-connect-login');
    if (!show) {
      existing?.remove();
      return;
    }
    if (existing) return;
    const link = document.createElement('a');
    link.className = 'scs-manager--nextcloud-connect-login';
    link.href = `${Drupal.url('user/login/openid_connect')}?destination=${encodeURIComponent(
      window.location.pathname + window.location.search,
    )}`;
    link.textContent = Drupal.t('Log in again');
    statusEl.insertAdjacentElement('afterend', link);
  }

  function updateStatusCheckResult(fieldset, message, status = '', title = '', method = '') {
    const resultEl = fieldset?.querySelector('.scs-manager--nextcloud-status-check-result');
    if (resultEl) {
      resultEl.textContent = message;
      resultEl.dataset.status = status;
      resultEl.dataset.method = method;
      resultEl.title = title;
    }
  }

  /**
   * Reloads a block the server rendered as "not connected" once the status
   * check finds a connection, so the page shows what needs the credentials.
   *
   * The guard in sessionStorage stops a reload loop when the server keeps
   * rendering the block although the status check succeeds.
   *
   * @return {boolean} TRUE when the page reloads.
   */
  function reloadOnceAfterConnect(container) {
    if (container.dataset.reloadOnConnect !== '1') return false;
    const guard = `${RELOAD_GUARD_KEY}:${window.location.pathname}`;
    try {
      if (window.sessionStorage.getItem(guard)) {
        window.sessionStorage.removeItem(guard);
        return false;
      }
      window.sessionStorage.setItem(guard, '1');
    } catch (_) {
      return false;
    }
    window.location.reload();
    return true;
  }

  function setConnectButtonsVisible(container, visible) {
    getConnectButtons(container).forEach((btn) => {
      btn.hidden = !visible;
      btn.classList.toggle('scs-manager--nextcloud-connect-btn--hidden', !visible);
    });
  }

  async function updateInlineStatus(container, isVerifying = false) {
    const fieldset = container.closest('fieldset');
    const statusEl = container.querySelector('.scs-manager--nextcloud-connect-status-inline');
    const connectBtns = getConnectButtons(container);
    const fallbackHint = container.querySelector('.scs-manager--nextcloud-connect-fallback-hint');
    const verifyBtn = fieldset?.querySelector('.scs-manager--nextcloud-verify-btn');
    if (!statusEl) return;

    if (fallbackHint) fallbackHint.hidden = true;
    if (verifyBtn && isVerifying) verifyBtn.disabled = true;
    if (isVerifying) updateStatusCheckResult(fieldset, Drupal.t('Checking...'), 'checking', '', '');
    if (!isVerifying && useBearerToken()) {
      statusEl.textContent = Drupal.t('Checking SSO connection…');
      statusEl.dataset.status = 'checking';
    }

    try {
      const res = await fetchWithTimeout(STATUS_URL);
      const data = await parseJsonResponse(res);
      const message = getStatusMessage(data);
      const statusTitle = getStatusTitle(data);
      if (data.connected) {
        if (!isVerifying && reloadOnceAfterConnect(container)) return;
        toggleLoginLink(statusEl, false);
        statusEl.textContent = message;
        statusEl.dataset.status = 'connected';
        statusEl.dataset.method = data.method || '';
        statusEl.title = statusTitle;
        updateStatusCheckResult(fieldset, message, 'connected', statusTitle, data.method || '');
        setConnectButtonsVisible(container, false);
        if (fallbackHint) fallbackHint.hidden = true;
      } else {
        const loginExpired = Boolean(data.login_expired);
        statusEl.textContent = message;
        statusEl.dataset.status = loginExpired ? 'login-expired' : 'disconnected';
        statusEl.dataset.method = '';
        statusEl.title = statusTitle;
        toggleLoginLink(statusEl, loginExpired);
        updateStatusCheckResult(fieldset, message, statusEl.dataset.status, statusTitle, '');
        setConnectButtonsVisible(
          container,
          !loginExpired && (!useBearerToken() || Boolean(data.bearer_error)),
        );
        if (fallbackHint) fallbackHint.hidden = false;
      }
    } catch (e) {
      const errMsg = e?.message || Drupal.t('Unable to check status');
      statusEl.textContent = errMsg;
      statusEl.dataset.status = 'error';
      updateStatusCheckResult(fieldset, errMsg, 'error', '', '');
      setConnectButtonsVisible(container, true);
      if (fallbackHint) fallbackHint.hidden = false;
    }
    if (verifyBtn) verifyBtn.disabled = false;
    connectBtns.forEach((btn) => {
      btn.disabled = false;
    });
  }

  async function fetchNextcloudStatus() {
    const res = await fetchWithTimeout(STATUS_URL);
    return parseJsonResponse(res);
  }

  /**
   * Login Flow v2 popup (manual Drive login) — used when SSO bearer check failed.
   */
  async function runManualConnectFlow(container, onSuccess) {
    const statusInline = container.querySelector('.scs-manager--nextcloud-connect-status-inline');
    if (statusInline) {
      statusInline.textContent = Drupal.t('Opening Drive login…');
      statusInline.dataset.status = 'checking';
    } else {
      setModalState(container, 'loading', Drupal.t('Opening Nextcloud login...'));
    }

    try {
      const initRes = await fetchWithOptions(INIT_URL, { method: 'POST', body: JSON.stringify({}) });
      const initData = await parseJsonResponse(initRes);
      if (initData.error || !initData.loginUrl) {
        setModalState(container, 'error', initData.error || Drupal.t('Failed to start Nextcloud login'));
        return;
      }
      const { loginUrl, pollToken, pollEndpoint } = initData;
      const popup = window.open(loginUrl, 'nextcloud_connect', `width=${POPUP_WIDTH},height=${POPUP_HEIGHT},scrollbars=yes,resizable=yes`);
      if (!popup) {
        setModalState(container, 'error', Drupal.t('Please allow popups for this site to connect Nextcloud.'));
        return;
      }
      setModalState(container, 'loading', Drupal.t('Complete the login in the popup window...'));

      const pollInterval = setInterval(async () => {
        if (popup.closed) {
          clearInterval(pollInterval);
          setModalState(container, '', '');
          if (container.classList.contains('scs-manager--nextcloud-connect-inline') && onSuccess) {
            updateInlineStatus(container);
          }
          return;
        }
        try {
          const formData = new FormData();
          formData.append('pollToken', pollToken);
          formData.append('pollEndpoint', pollEndpoint);
          const pollRes = await fetchWithOptions(POLL_URL, {
            method: 'POST',
            body: formData,
            headers: {},
          });
          const pollData = await parseJsonResponse(pollRes);
          if (pollData.success) {
            clearInterval(pollInterval);
            popup.close();
            setModalState(container, 'success', Drupal.t('Nextcloud connected successfully!'));
            hideModal(container);
            if (container.classList.contains('scs-manager--nextcloud-connect-inline') && onSuccess) {
              onSuccess();
            }
          } else if (pollData.error && !pollData.pending) {
            clearInterval(pollInterval);
            popup.close();
            setModalState(container, 'error', pollData.error);
          }
        } catch (_) {}
      }, POLL_INTERVAL_MS);
    } catch (e) {
      setModalState(container, 'error', e.message || Drupal.t('Connection failed'));
    }
  }

  async function fetchConnectionStatus() {
    try {
      return await fetchNextcloudStatus();
    } catch (_) {
      return { connected: false };
    }
  }

  /**
   * When Bearer SSO is enabled but fails, fall back to Login Flow v2 popup.
   */
  async function runBearerOrManualConnect(container, onSuccess) {
    setModalState(container, 'loading', Drupal.t('Checking SSO connection…'));
    const data = await fetchConnectionStatus();
    if (data.connected) {
      await updateInlineStatus(container);
      setModalState(container, 'success', Drupal.t('Nextcloud connected via SSO'), data.method || 'bearer');
      hideModal(container);
      if (onSuccess) {
        onSuccess();
      }
      return;
    }
    await runManualConnectFlow(container, onSuccess);
  }

  async function runConnectFlow(container, onSuccess) {
    if (useBearerToken()) {
      await runBearerOrManualConnect(container, onSuccess);
      return;
    }

    await runManualConnectFlow(container, onSuccess);
  }

  Drupal.sodaScsManagerNextcloudConnect = {
    fetchStatus: fetchNextcloudStatus,
    useBearerToken,
    updateInlineStatus,
    runManualConnectFlow,
    runBearerOrManualConnect,
  };

  Drupal.behaviors.nextcloudConnect = {
    attach(context) {
      once('nextcloud-connect', '.scs-manager--nextcloud-connect-wrapper', context).forEach((container) => {
        const isInline = container.classList.contains('scs-manager--nextcloud-connect-inline');
        const verifyBtn = container.closest('fieldset')?.querySelector('.scs-manager--nextcloud-verify-btn');

        getConnectButtons(container).forEach((connectBtn) => {
          connectBtn.addEventListener('click', () => {
            const onSuccess = isInline
              ? () => {
                  if (container.dataset.reloadOnConnect === '1') {
                    window.location.reload();
                    return;
                  }
                  updateInlineStatus(container);
                }
              : undefined;
            if (useBearerToken()) {
              runBearerOrManualConnect(container, onSuccess);
              return;
            }
            runConnectFlow(container, onSuccess);
          });
        });

        if (verifyBtn) {
          verifyBtn.addEventListener('click', () => updateInlineStatus(container, true));
        }

        if (isInline) {
          const inIntroWizard = container.closest('#scs-manager--coworking-intro');
          if (!inIntroWizard) {
            updateInlineStatus(container);
          }
        } else {
          initModalDismiss(container);
          checkStatusAndShowModal();
        }
      });
    },
  };
})(Drupal, drupalSettings, once);
