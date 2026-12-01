/**
 * Cookies Consent – spuštění cookie lišty (orestbida/cookieconsent v3) a napojení na GTM.
 *
 * Konfiguraci připraví PHP do <script type="application/json" id="cookies-consent-config">.
 * `consent default` nastavuje už inline skript v <head> (z uložené cookie); tady se posílá:
 *
 *   gtag('consent', 'update', {...})      po každém rozhodnutí i při každém načtení stránky
 *                                         s platným souhlasem
 *   dataLayer.push({
 *     event: 'cookie_consent_update',
 *     consent_trigger: 'first' | 'stored' | 'change',
 *     consent_known: true,
 *     consent_categories: ['necessary', 'analytics'],
 *     consent_services: ['ga4']
 *   })
 *
 * Prvky s data-cc="show-preferencesModal" otevírají podrobné nastavení (obsluhuje knihovna);
 * pokud mají atribut hidden, odstraní se – bez JavaScriptu tak zůstanou skryté.
 */
(function () {
  'use strict';

  var el = document.getElementById('cookies-consent-config');
  var CC = window.CookieConsent;
  if (!el || !CC) {
    return;
  }

  var cfg;
  try {
    cfg = JSON.parse(el.textContent);
  } catch (e) {
    return;
  }

  window.dataLayer = window.dataLayer || [];
  if (typeof window.gtag !== 'function') {
    window.gtag = function () {
      window.dataLayer.push(arguments);
    };
  }

  var consentMap = cfg.consentMap || {};
  var clearDomains = cfg.clearDomains || [];
  var servicesByCategory = cfg.servicesByCategory || {};
  delete cfg.consentMap;
  delete cfg.clearDomains;
  delete cfg.servicesByCategory;

  var host = location.hostname;

  /** Pravidla mazání: řetězec → RegExp, každé pravidlo i pro domény navíc (např. .tul.cz). */
  function rules(list) {
    var out = [];
    (list || []).forEach(function (rule) {
      var re;
      try {
        re = new RegExp(rule.name);
      } catch (e) {
        return;
      }
      out.push({ name: re });
      clearDomains.forEach(function (domain) {
        if (domain && domain !== host) {
          out.push({ name: re, domain: domain });
        }
      });
    });
    return out;
  }

  Object.keys(cfg.categories || {}).forEach(function (name) {
    var category = cfg.categories[name];
    if (category.autoClear) {
      category.autoClear.cookies = rules(category.autoClear.cookies);
    }
  });

  // Prázdná doména v tabulkách cookies = aktuální host.
  Object.keys((cfg.language && cfg.language.translations) || {}).forEach(function (lang) {
    var pm = cfg.language.translations[lang].preferencesModal || {};
    (pm.sections || []).forEach(function (section) {
      ((section.cookieTable && section.cookieTable.body) || []).forEach(function (row) {
        if (!row.domain) {
          row.domain = host;
        }
      });
    });
  });

  var firstConsent = false;

  function send(trigger) {
    var prefs = CC.getUserPreferences();
    var accepted = prefs.acceptedCategories || [];
    var services = [];
    var signals = {};

    Object.keys(consentMap).forEach(function (category) {
      var granted = category === 'necessary' || accepted.indexOf(category) > -1;
      consentMap[category].forEach(function (signal) {
        signals[signal] = granted ? 'granted' : 'denied';
      });
    });

    accepted.forEach(function (category) {
      services = services.concat(servicesByCategory[category] || []);
    });

    window.gtag('consent', 'update', signals);
    window.dataLayer.push({
      event: 'cookie_consent_update',
      consent_trigger: trigger,
      consent_known: true,
      consent_categories: accepted.slice(),
      consent_services: services
    });
  }

  cfg.onFirstConsent = function () {
    firstConsent = true;
  };
  cfg.onConsent = function () {
    send(firstConsent ? 'first' : 'stored');
  };
  cfg.onChange = function () {
    send('change');
  };

  CC.run(cfg);

  var links = document.querySelectorAll('[data-cc="show-preferencesModal"][hidden]');
  for (var i = 0; i < links.length; i++) {
    links[i].removeAttribute('hidden');
  }
})();
