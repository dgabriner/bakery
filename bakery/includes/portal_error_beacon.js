/**
 * Portal browser error beacon. Posts uncaught errors and unhandled promise
 * rejections to the existing client-error endpoint. Max 5 reports per page view.
 */
(function () {
  'use strict';

  var MAX_PER_PAGE = 5;
  var sent = 0;

  function baseUrl() {
    var meta = document.querySelector('meta[name="app-base-url"]');
    return meta ? String(meta.content || '/') : '/';
  }

  function send(kind, message, stack) {
    if (sent >= MAX_PER_PAGE) {
      return;
    }
    sent += 1;
    var buildMeta = document.querySelector('meta[name="app-build"]');
    var body = new URLSearchParams();
    body.set('kind', kind || 'error');
    body.set('area', 'portal');
    body.set('message', String(message || '').slice(0, 500));
    body.set('stack_head', String(stack || '').slice(0, 2000));
    body.set('page', String(window.location.pathname || '').slice(0, 1024));
    body.set('href', String(window.location.href || '').slice(0, 1024));
    body.set('build', buildMeta ? String(buildMeta.content || '') : '');
    var url = baseUrl() + 'client_error_api.php';
    try {
      if (navigator.sendBeacon) {
        navigator.sendBeacon(url, body);
        return;
      }
    } catch (ignore) {}
    try {
      fetch(url, {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        keepalive: true
      }).catch(function () {});
    } catch (ignore2) {}
  }

  window.addEventListener('unhandledrejection', function (event) {
    var reason = event && event.reason;
    var message = 'unhandledrejection';
    var stack = '';
    if (reason && typeof reason === 'object') {
      message = String(reason.message || reason.error || message);
      stack = String(reason.stack || '');
    } else if (reason != null) {
      message = String(reason);
    }
    send('unhandledrejection', message, stack);
  });

  window.addEventListener('error', function (event) {
    var message = (event && event.message) ? String(event.message) : 'error';
    var stack = (event && event.error && event.error.stack) ? String(event.error.stack) : '';
    send('error', message, stack);
  });
}());
