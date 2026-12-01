# Cookies Consent – Grav plugin

Google Tag Manager with **Google Consent Mode v2** and the
[orestbida/cookieconsent v3](https://github.com/orestbida/cookieconsent) cookie banner for
[Grav 2](https://getgrav.org).

You enter the GTM container ID in Admin; the plugin puts the consent defaults, GTM and the cookie
banner into `<head>` in the right order and tells GTM what the visitor agreed to. Measurement tags
(GA4, Clarity, Ads…) are configured in GTM, not in the plugin.

## Features

- **Correct order in `<head>`**, right after `<meta charset>`: consent defaults → GTM → banner config.
  Works with any theme, no template changes needed.
- **No race for returning visitors.** `consent default` is built synchronously from the stored
  consent cookie, so GTM starts with the visitor's real choice, not with `denied` followed by a late update.
- **Three categories** mapped to Consent Mode v2 signals:

  | Category | Signals |
  |---|---|
  | necessary (always on) | `functionality_storage`, `security_storage` |
  | analytics | `analytics_storage` |
  | marketing | `ad_storage`, `ad_user_data`, `ad_personalization`, `personalization_storage` |

  A category without an enabled service is not shown in the banner and its signals stay `denied`.
- **Services** (GA4, Microsoft Clarity, Google Ads, Meta Pixel, or your own) fill the cookie tables
  and define which first-party cookies are removed when consent is withdrawn. Consent is given per
  category; the banner has no per-service switches.
- **dataLayer event** `cookie_consent_update` for tags without native Consent Mode support.
- **Texts in Czech, German and English**; the banner title and description can be overridden per
  language in Admin.
- **Accessible** (WCAG 2.2 AA): focus trap, visible focus, 44 px targets, `prefers-reduced-motion`,
  forced colors, "Reject" as prominent as "Accept" (EDPB guidance).
- **No CDN**: the library is bundled (`assets/vendor`, CookieConsent 3.3.0, MIT).

## Requirements

- Grav 2.0+, PHP 8.3+
- Admin 2 for the settings form (optional – the plugin can be configured in YAML)

## Installation

**Admin 2:** *Plugins → Add* and search for *Cookies Consent*.

**GPM:** `bin/gpm install cookies-consent`

**Manually:** download the ZIP of the latest
[release](https://github.com/stepanhalir/grav-plugin-cookies-consent/releases) and upload it in
Admin 2 (*Tools → Direct Install*), or unpack it to `user/plugins/cookies-consent`.
Updating works the same way: upload the newer ZIP, your settings in `user/config` stay.

## Configuration

Admin 2 → *Plugins → Cookies Consent*, saved to `user/config/plugins/cookies-consent.yaml`.
All options with comments are in [`cookies-consent.yaml`](cookies-consent.yaml).

| Option | Default | |
|---|---|---|
| `gtm_id` | empty | `GTM-XXXXXXX`. Empty or invalid = no GTM, the banner still works. |
| `noscript_iframe` | `false` | GTM `<noscript>` iframe. Off: without JS no consent can be given. |
| `services` | `ga4` | Catalog services you actually use in GTM. |
| `custom_services` | `[]` | Services outside the catalog (key, name, category, cookies). |
| `consent_mode.wait_for_update` | `500` | ms Google tags wait for the decision on the first visit. |
| `consent_mode.ads_data_redaction` | `true` | Redact ad identifiers when marketing is denied. |
| `consent_mode.url_passthrough` | `false` | Pass gclid/dclid in URLs (Google Ads sites). |
| `gui.*` | box, bottom right | Banner and preferences layout, equal-weight buttons. |
| `revision` | `0` | Increase to ask all visitors for consent again. |
| `cookie.clear_domains` | `[]` | Extra domains to remove cookies from (e.g. `.example.com`). |
| `theme_css` | `true` | Map the banner colors and font to the theme's CSS custom properties. |
| `hide_from_bots` | `true` | Don't show the banner to crawlers. |
| `privacy_url`, `contact_email` | empty | Privacy policy link (opens in a new window) and contact section. |
| `texts` | `[]` | Banner title and description per language code. |

### "Cookie settings" link

Add a button anywhere in your theme (typically the footer) to let visitors change their choice:

```twig
{% if config.plugins['cookies-consent'].enabled %}
  <button type="button" data-cc="show-preferencesModal" aria-haspopup="dialog" hidden>
    {{ 'PLUGIN_COOKIES_CONSENT.SETTINGS_LINK'|t }}
  </button>
{% endif %}
```

The `hidden` attribute is removed by the plugin's script, so the button stays hidden without JavaScript.

## Setting up GTM

The plugin sends Consent Mode signals and a dataLayer event; everything else is up to your container.

**Google tag / GA4** use the built-in consent checks – nothing else to do. Optionally:

- Set the Google tag parameter **`cookie_domain`** to your host (e.g. `www.example.com`). With the
  default `auto`, GA4 writes `_ga` to the top-level domain, and the banner can only remove cookies on
  the current host (or on domains listed in `cookie.clear_domains`).
- If nothing may be sent to Google before consent, add *Additional consent checks* →
  `analytics_storage` to the Google tag (basic Consent Mode). Without it, GA4 sends cookieless pings
  before consent (advanced Consent Mode).

**Tags without Consent Mode** (Clarity, Meta Pixel, Hotjar…): fire them on a *Custom Event* trigger
`cookie_consent_update` with a condition on the dataLayer variable `consent_categories` (or
`consent_services`).

The event is pushed after every decision and on every page load with a valid stored consent:

```js
dataLayer.push({
  event: 'cookie_consent_update',
  consent_trigger: 'first',          // 'first' | 'stored' | 'change'
  consent_known: true,
  consent_categories: ['necessary', 'analytics'],
  consent_services: ['ga4']
});
```

Before GTM loads, the plugin also pushes `consent_known`, `consent_categories` and
`consent_services` (without an event), so they are available from the *Consent Initialization* trigger on.

## Content Security Policy

The plugin adds two small inline scripts (consent defaults, GTM loader) and an inline JSON block.
With a strict CSP allow them (hash or nonce) and the GTM domains.

## Development

The tests run against a Grav installation whose `user/plugins/cookies-consent` is this repository.
Link it (Windows: `mklink /J`, Linux/macOS: `ln -s`) or copy it there; the tests refuse to run
against a different copy.

```bash
npm install
npx playwright install webkit firefox

# Grav root, if the repository is not inside user/plugins
export GRAV_ROOT=/path/to/grav

npm run test:smoke          # PHP: config, translations, HTML injection, consent defaults (needs Node)
npm run test:e2e            # Playwright: Edge, WebKit, Firefox; axe-core WCAG 2.2 AA
npm run test:e2e:pipeline   # the same with CSS/JS pipeline and minification (production setup)
```

The e2e tests start their own PHP servers on ports 8091 and 8092 with test configuration in
`tests/e2e/env/` (via `GRAV_ENVIRONMENT_PATH`), so the site's own config stays untouched.

GPM installs the plugin into the folder named after the first `*.yaml` in the repository root other
than `blueprints.yaml` and `languages.yaml` – keep `cookies-consent.yaml` the only one.

### Releasing

1. Bump `version` in `blueprints.yaml` (and `package.json`).
2. Add the entry to `CHANGELOG.md` (`# vX.Y.Z`, `## YYYY-MM-DD`).
3. Commit, tag `X.Y.Z` (without `v`, keep it consistent) and publish a GitHub release.

The Grav repository picks up new releases automatically within about an hour. Development files are
excluded from release archives by `.gitattributes`.

## Credits

- [CookieConsent](https://github.com/orestbida/cookieconsent) 3.3.0 by Orest Bida, MIT –
  `assets/vendor/LICENSE-cookieconsent.txt`

## License

MIT – see [LICENSE](LICENSE).
