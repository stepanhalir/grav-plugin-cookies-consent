# v1.0.0
## 2026-12-01

1. [](#new)
    * Google Tag Manager loader with the container ID set in Admin
    * Google Consent Mode v2: `consent default` built synchronously from the stored consent cookie before GTM starts, `consent update` after every decision
    * Cookie banner orestbida/cookieconsent 3.3.0 (bundled, no CDN) with three categories: necessary, analytics, marketing
    * Service catalog (GA4, Microsoft Clarity, Google Ads, Meta Pixel) and custom services with cookie tables and automatic cookie removal on withdrawal
    * `cookie_consent_update` dataLayer event with `consent_trigger`, `consent_categories` and `consent_services`
    * Czech, German and English texts, title and description overridable per language in Admin
    * Styling mapped to theme design tokens, WCAG 2.2 AA (focus, 44 px targets, reduced motion, forced colors)
