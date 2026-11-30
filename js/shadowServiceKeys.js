(function (Drupal, once) {
  Drupal.behaviors.shadowServiceKeys = {
    attach: function (context, settings) {
      once('shadowServiceKeys', 'html', context).forEach(function () {
        const passwordElements = context.querySelectorAll('.soda-scs-manager--service-password, .field--name-servicepassword .field__item');
        if (passwordElements.length > 0) {
          const shadowValue = Drupal.t('***click_to_view***');
          passwordElements.forEach(function (element) {
            const passwordValue = element.textContent;
            if (element.closest('.application__details-card--endpoint-access, .application__details-card--database-access')) {
              const button = document.createElement('button');
              const value = document.createElement('code');
              const status = document.createElement('span');
              button.type = 'button';
              button.className = 'btn btn--secondary scs-manager--credential-toggle';
              button.textContent = Drupal.t('Show and copy');
              button.setAttribute('aria-expanded', 'false');
              value.className = 'scs-manager--credential-value';
              value.hidden = true;
              status.className = 'scs-manager--credential-status';
              status.setAttribute('role', 'status');
              element.replaceChildren(button, value, status);
              button.addEventListener('click', async function () {
                const isVisible = button.getAttribute('aria-expanded') === 'true';
                button.setAttribute('aria-expanded', String(!isVisible));
                button.textContent = isVisible ? Drupal.t('Show and copy') : Drupal.t('Hide');
                value.hidden = isVisible;
                value.textContent = isVisible ? '' : passwordValue;
                status.textContent = '';
                if (!isVisible) {
                  try {
                    await navigator.clipboard.writeText(passwordValue);
                    if (button.getAttribute('aria-expanded') === 'true') {
                      status.textContent = Drupal.t('Copied to clipboard.');
                    }
                  }
                  catch (error) {
                    if (button.getAttribute('aria-expanded') === 'true') {
                      status.textContent = Drupal.t('Could not copy to clipboard.');
                    }
                  }
                }
              });
              return;
            }
            element.textContent = shadowValue;
            element.addEventListener('click', function () {
              if (element.textContent === shadowValue) {
                const el = document.createElement('textarea');
                el.value = passwordValue;
                document.body.appendChild(el);
                el.select();
                document.execCommand('copy');
                document.body.removeChild(el);
                const popup = document.createElement('div');
                popup.className = 'scs-manager--copy-confirmation';
                // Only the click position stays inline; the look is theme CSS.
                popup.style.top = event.clientY + 'px';
                popup.style.left = event.clientX + 'px';
                popup.textContent = Drupal.t('Password copied to clipboard.');
                document.body.appendChild(popup);
                setTimeout(function () {
                    document.body.removeChild(popup);
                }, 2000);
                element.textContent = passwordValue;
              } else {
                element.textContent = shadowValue;
              }
            });
          });
        }
      });
    }
  };
})(Drupal, once);

