(function () {
  'use strict';
  if (!window.ICCVA_TRACK || !ICCVA_TRACK.ajaxUrl) return;

  var consentKey = 'iccva_analytics_consent';
  var visitorKey = 'iccva_visitor_id';
  var sessionKey = 'iccva_session_id';
  var activityKey = 'iccva_last_activity';
  var activityInstalled = false;
  var lastActivityWrite = 0;

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = Math.random() * 16 | 0;
      return (c === 'x' ? r : (r & 3 | 8)).toString(16);
    });
  }

  function getCookie(name) {
    var match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.$?*|{}()[\]\\/+^]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  function setCookie(name, value, days) {
    var expires = new Date(Date.now() + days * 864e5).toUTCString();
    document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
  }

  function showConsent() {
    if (document.getElementById('iccva-consent-box')) return;
    var box = document.createElement('div');
    box.id = 'iccva-consent-box';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-label', 'Analytics preferences');
    box.style.cssText = 'position:fixed;z-index:999999;left:16px;right:16px;bottom:16px;max-width:520px;margin:auto;background:#fff;color:#0f172a;border:1px solid #e2e8f0;border-radius:10px;padding:16px;box-shadow:0 8px 30px rgba(15,23,42,.16);font:14px/1.5 Arial,sans-serif';
    var text = document.createElement('p');
    text.textContent = 'We use privacy-conscious analytics to understand website visits and improve this site. You can accept or decline analytics.';
    text.style.margin = '0 0 12px';
    var accept = document.createElement('button');
    accept.type = 'button'; accept.textContent = 'Accept analytics';
    accept.style.cssText = 'background:#ff9933;color:#fff;border:0;border-radius:6px;padding:9px 13px;margin-right:8px;cursor:pointer';
    var reject = document.createElement('button');
    reject.type = 'button'; reject.textContent = 'Decline';
    reject.style.cssText = 'background:#f1f5f9;color:#334155;border:0;border-radius:6px;padding:9px 13px;cursor:pointer';
    accept.addEventListener('click', function () {
      try { localStorage.setItem(consentKey, 'yes'); } catch (e) {}
      box.remove(); startTracking();
    });
    reject.addEventListener('click', function () {
      try { localStorage.setItem(consentKey, 'no'); } catch (e) {}
      box.remove();
    });
    box.appendChild(text); box.appendChild(accept); box.appendChild(reject); document.body.appendChild(box);
  }

  function installActivityTracking() {
    if (activityInstalled) return;
    activityInstalled = true;
    var markActivity = function () {
      var now = Date.now();
      // Throttle cookie writes while still recording real user activity across long-lived pages.
      if (now - lastActivityWrite >= 10000) {
        lastActivityWrite = now;
        setCookie(activityKey, String(now), 1);
      }
    };
    ['pointerdown', 'keydown', 'scroll', 'touchstart', 'click'].forEach(function (eventName) {
      document.addEventListener(eventName, markActivity, { passive: true });
    });
  }

  function sendTrack(latitude, longitude) {
    var visitor = getCookie(visitorKey);
    if (!/^[0-9a-f-]{36}$/i.test(visitor)) { visitor = uuid(); setCookie(visitorKey, visitor, 180); }
    var session = getCookie(sessionKey);
    var lastActivity = parseInt(getCookie(activityKey) || '0', 10);
    var timeoutMinutes = parseInt(ICCVA_TRACK.sessionTimeoutMinutes, 10);
    if (!Number.isFinite(timeoutMinutes) || timeoutMinutes < 1) timeoutMinutes = 30;
    var timeoutMs = timeoutMinutes * 60 * 1000;
    if (!/^[0-9a-f-]{36}$/i.test(session) || !lastActivity || (Date.now() - lastActivity) >= timeoutMs) session = uuid();
    setCookie(sessionKey, session, 1);
    setCookie(activityKey, String(Date.now()), 1);

    var body = new URLSearchParams();
    body.set('action', 'iccva_track');
    body.set('visitor_id', visitor);
    body.set('session_id', session);
    body.set('page_url', location.href);
    body.set('page_title', document.title);
    body.set('referrer', document.referrer || '');
    // Send the visitor device's actual Unix timestamp and IANA timezone.
    // Date.now() is timezone-independent; it must not be manually offset by +05:30.
    body.set('client_timestamp', String(Date.now()));
    var visitorTimezone = '';
    try {
      visitorTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
    } catch (e) {}
    body.set('visitor_timezone', visitorTimezone);
    if (typeof latitude === 'number' && typeof longitude === 'number') {
      body.set('latitude', String(latitude));
      body.set('longitude', String(longitude));
    }

    fetch(ICCVA_TRACK.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
      keepalive: true
    }).catch(function () {});
  }

  function startTracking() {
    installActivityTracking();
    // The consent popup is controlled only by the explicit setting.
    // A saved "decline" is respected only while consent is required.
    if (Number(ICCVA_TRACK.consentRequired) === 1) {
      var choice = '';
      try { choice = localStorage.getItem(consentKey) || ''; } catch (e) {}
      if (choice !== 'yes') return;
    }

    if (Number(ICCVA_TRACK.collectLocation) !== 1) {
      sendTrack(null, null);
      return;
    }

    // Precise GPS is optional and requested only when the admin enables it.
    // Browser permission is required; without it, analytics still records a visit without coordinates.
    if (!window.isSecureContext || !navigator.geolocation) {
      sendTrack(null, null);
      return;
    }

    navigator.geolocation.getCurrentPosition(
      function (position) {
        sendTrack(position.coords.latitude, position.coords.longitude);
      },
      function () {
        sendTrack(null, null);
      },
      { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 }
    );
  }

  if (Number(ICCVA_TRACK.consentRequired) === 1) {
    var choice = '';
    try { choice = localStorage.getItem(consentKey) || ''; } catch (e) {}
    if (choice === 'yes') startTracking();
    else if (choice !== 'no') {
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', showConsent);
      else showConsent();
    }
  } else {
    // OFF means no consent banner and no stale decline state can block tracking.
    startTracking();
  }
})();
