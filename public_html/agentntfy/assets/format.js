/*
 * Time formatting for the AgentNtfy inspector: ISO 8601 in the viewer's local time with the
 * UTC offset in force at that instant, built by hand so the text is the same in every browser
 * language. No locale or Intl calls, no DOM parsing of strings.
 */
(function (root) {
  'use strict';

  function pad(n, width) {
    var s = String(Math.abs(n));
    while (s.length < width) {
      s = '0' + s;
    }
    return s;
  }

  function validSeconds(unixSeconds) {
    var n = Number(unixSeconds);
    return unixSeconds !== null && isFinite(n) && n > 0 ? Math.floor(n) : 0;
  }

  // "2026-12-08T14:58:03Z", or "" for a missing or zero time.
  function isoUtc(unixSeconds) {
    var s = validSeconds(unixSeconds);
    if (!s) {
      return '';
    }
    var d = new Date(s * 1000);
    return pad(d.getUTCFullYear(), 4) + '-' + pad(d.getUTCMonth() + 1, 2) + '-' + pad(d.getUTCDate(), 2) +
      'T' + pad(d.getUTCHours(), 2) + ':' + pad(d.getUTCMinutes(), 2) + ':' + pad(d.getUTCSeconds(), 2) + 'Z';
  }

  // "2026-12-08T11:58:03-03:00". offsetMinutes (east of UTC) is for tests; by default it is the
  // browser's offset at that instant, so a winter message keeps its winter offset.
  function isoLocal(unixSeconds, offsetMinutes) {
    var s = validSeconds(unixSeconds);
    if (!s) {
      return '';
    }
    var ms = s * 1000;
    var offset = typeof offsetMinutes === 'number' && isFinite(offsetMinutes)
      ? Math.round(offsetMinutes)
      : -new Date(ms).getTimezoneOffset();
    // Shift the instant by the offset and read it back with the UTC getters: the result is the
    // wall-clock time in that zone, independent of the machine's own zone.
    var d = new Date(ms + offset * 60000);
    return pad(d.getUTCFullYear(), 4) + '-' + pad(d.getUTCMonth() + 1, 2) + '-' + pad(d.getUTCDate(), 2) +
      'T' + pad(d.getUTCHours(), 2) + ':' + pad(d.getUTCMinutes(), 2) + ':' + pad(d.getUTCSeconds(), 2) +
      (offset < 0 ? '-' : '+') + pad(Math.floor(Math.abs(offset) / 60), 2) + ':' + pad(Math.abs(offset) % 60, 2);
  }

  // <time datetime="UTC">local</time>; text set with textContent only.
  function timeEl(doc, unixSeconds) {
    var el = doc.createElement('time');
    var utc = isoUtc(unixSeconds);
    if (utc) {
      el.setAttribute('datetime', utc);
      el.textContent = isoLocal(unixSeconds);
    }
    return el;
  }

  var api = { isoUtc: isoUtc, isoLocal: isoLocal, timeEl: timeEl };
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }
  root.AgentNtfyFormat = api;
})(typeof window !== 'undefined' ? window : globalThis);
