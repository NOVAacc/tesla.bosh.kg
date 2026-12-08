(() => {
  'use strict';
  const platform = window.TeslaMapPlatform;
  if (!platform?.native) return;

  const google = document.getElementById('googleSignIn');
  const apple = document.getElementById('appleSignIn');
  const providers = [google, apple];
  for (const link of providers) link.href = '#';
  const status = document.createElement('p');
  status.className = 'message';
  status.setAttribute('role', 'status');
  const continueLink = document.createElement('a');
  continueLink.textContent = 'Открыть подтверждение в браузере';
  continueLink.hidden = true;
  const cancel = document.createElement('button');
  cancel.type = 'button';
  cancel.className = 'secondary';
  cancel.textContent = 'Отменить вход';
  cancel.hidden = true;
  providers.at(-1).after(status, continueLink, cancel);

  const signIn = platform.ios ? window.Capacitor?.Plugins?.BoshSignIn : null;
  let active = false;
  let polling = false;
  let timer;

  async function authRequest(path, action, data) {
    const response = await platform.fetchData(path + '?action=' + action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...data, csrf })
    });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error);
    return result;
  }

  function pair(action) {
    return authRequest('/api/drive.php', action);
  }

  async function appleNative() {
    try {
      const { nonce } = await authRequest('/api/apple-native.php', 'start');
      const result = await signIn.signInWithApple({ nonce });
      if (result.cancelled) {
        finish('Вход отменён.');
        return;
      }
      await authRequest('/api/apple-native.php', 'finish', { code: result.code });
      location.reload();
    } catch (error) {
      const messages = {
        expired: 'Срок входа истёк. Попробуйте ещё раз.',
        existing_email: 'Эта почта уже используется. Войдите исходным способом.',
        apple_not_configured: 'Вход с Apple пока не настроен на сервере.'
      };
      finish(messages[error.message] || 'Не удалось войти с Apple. Попробуйте ещё раз.');
    }
  }

  function finish(message) {
    active = false;
    clearTimeout(timer);
    for (const link of providers) link.removeAttribute('aria-disabled');
    continueLink.hidden = true;
    continueLink.removeAttribute('href');
    cancel.hidden = true;
    cancel.disabled = false;
    status.textContent = message;
  }

  async function poll() {
    clearTimeout(timer);
    if (document.hidden || !active || polling || cancel.disabled || continueLink.hidden) return;
    polling = true;
    try {
      const result = await pair('poll');
      if (result.signedIn) {
        location.reload();
        return;
      }
      if (!cancel.disabled) timer = setTimeout(poll, 2500);
    } catch (error) {
      if (!cancel.disabled) finish(error.message === 'expired'
        ? 'Срок подтверждения истёк. Начните вход заново.'
        : 'Не удалось подтвердить вход. Попробуйте ещё раз.');
    } finally {
      polling = false;
    }
  }

  for (const link of providers) link.addEventListener('click', async event => {
    event.preventDefault();
    if (active) return;
    active = true;
    for (const button of providers) button.setAttribute('aria-disabled', 'true');
    const useApple = link === apple;
    status.textContent = useApple ? 'Готовим вход с Apple…' : 'Готовим вход через Google…';
    try {
      if (platform.ios && !signIn) throw new Error('missing_bridge');
      if (platform.ios && useApple) {
        await appleNative();
        return;
      }
      const result = await pair('start');
      if (signIn) {
        status.textContent = 'Код подтверждения: ' + result.code + '. Сверьте его в окне входа.';
        let completed;
        try {
          completed = await signIn.open({ provider: useApple ? 'apple' : 'google', token: result.token });
          const session = await pair('poll');
          if (session.signedIn) {
            location.reload();
            return;
          }
        } catch {
          // Clear an unfinished pairing if the system sheet could not complete.
        }
        try {
          await pair('cancel');
          finish(completed?.cancelled ? 'Вход отменён.' : 'Не удалось подтвердить вход. Попробуйте ещё раз.');
        } catch {
          location.reload();
        }
        return;
      }
      const url = platform.siteUrl('/drive-confirm#' + (useApple ? 'apple:' : '') + encodeURIComponent(result.token));
      status.textContent = 'Код подтверждения: ' + result.code + '. Сверьте его в браузере, затем вернитесь в приложение.';
      continueLink.href = url;
      continueLink.hidden = false;
      cancel.hidden = false;
      platform.openSite(url);
      timer = setTimeout(poll, 2500);
    } catch (error) {
      finish(error.message === 'wait'
        ? 'Подождите несколько секунд и попробуйте снова.'
        : 'Не удалось начать вход. Попробуйте ещё раз.');
    }
  });

  document.addEventListener('visibilitychange', () => void poll());
  cancel.addEventListener('click', async () => {
    cancel.disabled = true;
    clearTimeout(timer);
    try {
      await pair('cancel');
      finish('Вход отменён.');
    } catch {
      // Approval may have completed while cancellation was in flight.
      location.reload();
    }
  });
})();
