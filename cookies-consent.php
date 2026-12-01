<?php

namespace Grav\Plugin;

use Grav\Common\Plugin;

/**
 * Cookies Consent
 *
 * Google Tag Manager + Google Consent Mode v2 + cookie lišta orestbida/cookieconsent v3.
 * ID kontejneru GTM, služby a volby lišty se nastavují v Adminu
 * (user/config/plugins/cookies-consent.yaml), texty lišty jsou v languages.yaml pluginu.
 *
 * Plugin nezávisí na šabloně tématu: kód vkládá do hotového HTML výstupu
 * (onOutputGenerated), takže stejná složka funguje na libovolném webu s Gravem 2.
 *
 * Do <head> hned za <meta charset> vloží v tomto pořadí:
 *   1. inline skript: dataLayer, gtag(), `consent default` sestavený synchronně z cookie
 *      se souhlasem (vracející se návštěvník tak má správný stav dřív, než GTM spustí tagy),
 *      a proměnné consent_known / consent_categories / consent_services do dataLayer;
 *   2. loader GTM (jen s platným ID);
 *   3. <script type="application/json"> s konfigurací lišty pro assets/cookies-consent.js.
 *
 * Kategorie a signály Consent Mode v2:
 *   necessary (vždy)  functionality_storage, security_storage
 *   analytics         analytics_storage
 *   marketing         ad_storage, ad_user_data, ad_personalization, personalization_storage
 * Kategorie bez zapnuté služby se v liště nezobrazí a její signály zůstanou „denied“.
 *
 * Služby (GA4, Clarity…) do stránky nic nevkládají – to dělá GTM. Určují obsah lišty
 * (tabulky cookies, proměnná consent_services) a co se maže při odvolání souhlasu.
 * Souhlas se dává po kategoriích, jednotlivé služby se v liště nepřepínají.
 */
class CookiesConsentPlugin extends Plugin
{
    /** Volitelné kategorie v pořadí, v jakém se ukážou v liště. */
    public const OPTIONAL_CATEGORIES = ['analytics', 'marketing'];

    /** Signály Consent Mode v2 podle kategorie. */
    public const CONSENT_MAP = [
        'necessary' => ['functionality_storage', 'security_storage'],
        'analytics' => ['analytics_storage'],
        'marketing' => ['ad_storage', 'ad_user_data', 'ad_personalization', 'personalization_storage'],
    ];

    /**
     * Katalog služeb. `clear` = regulární výrazy názvů cookies první strany, které se smažou
     * při odvolání souhlasu. Texty a tabulky cookies jsou v languages.yaml (SERVICES.<klíč>).
     */
    public const SERVICE_CATALOG = [
        'ga4' => ['category' => 'analytics', 'label' => 'Google Analytics 4', 'clear' => ['^_ga($|_)', '^_gid$', '^_gat']],
        'clarity' => ['category' => 'analytics', 'label' => 'Microsoft Clarity', 'clear' => ['^_cl(ck|sk|tk)$']],
        'google_ads' => ['category' => 'marketing', 'label' => 'Google Ads', 'clear' => ['^_gcl_']],
        'meta_pixel' => ['category' => 'marketing', 'label' => 'Meta Pixel', 'clear' => ['^_fb[pc]$']],
    ];

    /** Značka vloženého kódu – brání dvojímu vložení. */
    protected const MARKER = 'data-cookies-consent';

    public static function getSubscribedEvents(): array
    {
        return [
            'onPluginsInitialized' => ['onPluginsInitialized', 0],
        ];
    }

    public function onPluginsInitialized(): void
    {
        if (!$this->isFrontendRequest()) {
            return;
        }

        $this->enable([
            'onTwigSiteVariables' => ['onTwigSiteVariables', 0],
            'onOutputGenerated' => ['onOutputGenerated', 0],
        ]);
    }

    /**
     * Styly a skripty lišty přes Asset manager tématu (vykreslí je {{ assets.css() }} a {{ assets.js() }}).
     * Skripty s defer: knihovna (vyšší priorita) se spustí před inicializací.
     */
    public function onTwigSiteVariables(): void
    {
        $assets = $this->grav['assets'];
        $assets->addCss('plugin://cookies-consent/assets/vendor/cookieconsent.css', ['priority' => 10]);
        if ($this->config->get('plugins.cookies-consent.theme_css', true)) {
            $assets->addCss('plugin://cookies-consent/assets/cookies-consent.css', ['priority' => 9]);
        }
        $assets->addJs('plugin://cookies-consent/assets/vendor/cookieconsent.umd.js', ['priority' => 10, 'loading' => 'defer']);
        $assets->addJs('plugin://cookies-consent/assets/cookies-consent.js', ['priority' => 9, 'loading' => 'defer']);
    }

    /**
     * Vloží Consent Mode, GTM a konfiguraci lišty do hotového HTML.
     */
    public function onOutputGenerated(): void
    {
        $page = $this->grav['page'] ?? null;
        if ($page && method_exists($page, 'templateFormat') && $page->templateFormat() !== 'html') {
            return;
        }

        $this->grav->output = $this->inject((string) $this->grav->output, $this->activeLanguage());
    }

    /**
     * Vrátí $html s vloženým kódem. Bez <head> nebo s již vloženým kódem vrátí $html beze změny.
     */
    public function inject(string $html, string $lang): string
    {
        if ($html === '' || str_contains($html, self::MARKER)) {
            return $html;
        }

        $anchor = null;
        if (preg_match('/<head\b[^>]*>/i', $html, $head, PREG_OFFSET_CAPTURE)) {
            $anchor = $head[0][1] + strlen($head[0][0]);
            // Za <meta charset>, pokud je v <head> (musí zůstat v prvních 1024 bajtech).
            if (preg_match('/<meta\s+charset\s*=[^>]*>/i', $html, $charset, PREG_OFFSET_CAPTURE, $anchor)
                && !preg_match('#</head>#i', substr($html, $anchor, $charset[0][1] - $anchor))) {
                $anchor = $charset[0][1] + strlen($charset[0][0]);
            }
        }
        if ($anchor === null) {
            return $html;
        }

        $html = substr_replace($html, "\n" . $this->headHtml($lang), $anchor, 0);

        $noscript = $this->noscriptHtml();
        if ($noscript !== '' && preg_match('/<body\b[^>]*>/i', $html, $body, PREG_OFFSET_CAPTURE)) {
            $html = substr_replace($html, "\n" . $noscript, $body[0][1] + strlen($body[0][0]), 0);
        }

        return $html;
    }

    /**
     * Kód do <head>: Consent Mode default, GTM, JSON konfigurace lišty.
     */
    public function headHtml(string $lang): string
    {
        $out = '<script ' . self::MARKER . '="consent">' . $this->consentDefaultJs() . "</script>\n";

        $gtm = $this->gtmId();
        if ($gtm !== null) {
            $out .= '<script ' . self::MARKER . '="gtm">'
                . "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});"
                . "var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;"
                . "j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);"
                . "})(window,document,'script','dataLayer'," . $this->json($gtm) . ");</script>\n";
        }

        $out .= '<script type="application/json" id="cookies-consent-config" ' . self::MARKER . '="config">'
            . $this->json($this->clientConfig($lang)) . "</script>\n";

        return $out;
    }

    /**
     * Inline skript s `consent default`. Čte cookie souhlasu stejně jako CookieConsent
     * (JSON v encodeURIComponent, platný jen při shodné revizi).
     */
    public function consentDefaultJs(): string
    {
        $cfg = (array) $this->config->get('plugins.cookies-consent.consent_mode', []);
        $params = [
            'cookie' => $this->cookieName(),
            'revision' => $this->revision(),
            'offered' => $this->categories(),
            'map' => self::CONSENT_MAP,
            'services' => $this->servicesByCategory(),
            'wait' => max(0, (int) ($cfg['wait_for_update'] ?? 500)),
            'redact' => (bool) ($cfg['ads_data_redaction'] ?? true),
            'passthrough' => (bool) ($cfg['url_passthrough'] ?? false),
        ];

        return <<<'JS'
window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}
(function(o){var c=null,k,i;
try{var m=document.cookie.match(new RegExp('(?:^|;\\s*)'+o.cookie+'=([^;]*)'));if(m){c=JSON.parse(decodeURIComponent(m[1]));}}catch(e){c=null;}
if(!c||c.revision!==o.revision||!(c.categories instanceof Array)){c=null;}
var cats=[],svc=[],s={};
if(c){for(i=0;i<c.categories.length;i++){if(o.offered.indexOf(c.categories[i])>-1){cats.push(c.categories[i]);}}}
for(k in o.map){for(i=0;i<o.map[k].length;i++){s[o.map[k][i]]=(k==='necessary'||cats.indexOf(k)>-1)?'granted':'denied';}}
if(!c&&o.wait){s.wait_for_update=o.wait;}
gtag('consent','default',s);
if(o.redact){gtag('set','ads_data_redaction',true);}
if(o.passthrough){gtag('set','url_passthrough',true);}
for(i=0;i<cats.length;i++){if(o.services[cats[i]]){svc=svc.concat(o.services[cats[i]]);}}
window.dataLayer.push({consent_known:!!c,consent_categories:cats,consent_services:svc});
})(
JS . $this->json($params) . ');';
    }

    public function noscriptHtml(): string
    {
        $gtm = $this->gtmId();
        if ($gtm === null || !$this->config->get('plugins.cookies-consent.noscript_iframe', false)) {
            return '';
        }

        return '<noscript ' . self::MARKER . '="noscript"><iframe src="https://www.googletagmanager.com/ns.html?id='
            . $gtm . '" height="0" width="0" style="display:none;visibility:hidden" title="Google Tag Manager"></iframe></noscript>';
    }

    /**
     * Platné ID kontejneru GTM, nebo null.
     */
    public function gtmId(): ?string
    {
        $id = strtoupper(trim((string) $this->config->get('plugins.cookies-consent.gtm_id', '')));

        return preg_match('/^GTM-[A-Z0-9]{4,12}$/', $id) ? $id : null;
    }

    /**
     * Klíče zapnutých služeb podle kategorie, např. ['analytics' => ['ga4']].
     *
     * @return array<string, string[]>
     */
    public function servicesByCategory(): array
    {
        $out = [];
        foreach ($this->services() as $key => $service) {
            $out[$service['category']][] = $key;
        }

        return $out;
    }

    /**
     * Zapnuté služby: katalog + vlastní služby z configu.
     *
     * @return array<string, array{category: string, label: string, clear: string[], custom: array<string, mixed>|null}>
     */
    public function services(): array
    {
        $enabled = $this->config->get('plugins.cookies-consent.services', []);
        // Admin ukládá {klíč: bool}, ruční config může mít i seznam klíčů.
        $keys = array_is_list((array) $enabled)
            ? array_map('strval', (array) $enabled)
            : array_keys(array_filter((array) $enabled));

        $services = [];
        foreach ($keys as $key) {
            if (isset(self::SERVICE_CATALOG[$key])) {
                $services[$key] = self::SERVICE_CATALOG[$key] + ['custom' => null];
            }
        }

        foreach ((array) $this->config->get('plugins.cookies-consent.custom_services', []) as $custom) {
            $key = (string) ($custom['key'] ?? '');
            $category = (string) ($custom['category'] ?? '');
            if (!preg_match('/^[a-z0-9_]{2,32}$/', $key) || isset($services[$key])
                || !in_array($category, self::OPTIONAL_CATEGORIES, true)) {
                continue;
            }
            $clear = [];
            foreach ((array) ($custom['cookies'] ?? []) as $cookie) {
                $name = (string) ($cookie['name'] ?? '');
                if (trim((string) ($cookie['domain'] ?? '')) === '' && preg_match('/^[A-Za-z0-9_.*-]+$/', $name)) {
                    $clear[] = '^' . str_replace('\*', '.*', preg_quote($name, '/')) . '$';
                }
            }
            $services[$key] = [
                'category' => $category,
                'label' => trim((string) ($custom['name'] ?? '')) ?: $key,
                'clear' => $clear,
                'custom' => (array) $custom,
            ];
        }

        return $services;
    }

    /**
     * Kategorie nabízené v liště: necessary + volitelné, ve kterých je aspoň jedna služba.
     *
     * @return string[]
     */
    public function categories(): array
    {
        $used = array_column($this->services(), 'category');

        return array_merge(['necessary'], array_values(array_filter(
            self::OPTIONAL_CATEGORIES,
            static fn (string $c): bool => in_array($c, $used, true)
        )));
    }

    /**
     * Konfigurace pro CookieConsent.run() v jazyce $lang (bez callbacků – ty doplní cookies-consent.js).
     * Regulární výrazy jsou řetězce, JS z nich udělá RegExp.
     *
     * @return array<string, mixed>
     */
    public function clientConfig(string $lang): array
    {
        $cfg = (array) $this->config->get('plugins.cookies-consent', []);
        $gui = (array) ($cfg['gui'] ?? []);
        $cookie = (array) ($cfg['cookie'] ?? []);
        $equal = (bool) ($gui['equal_weight_buttons'] ?? true);
        $flip = (bool) ($gui['flip_buttons'] ?? false);

        $categories = ['necessary' => ['enabled' => true, 'readOnly' => true]];
        // Služby se knihovně nepředávají: souhlas se dává po kategoriích (bez přepínačů
        // jednotlivých nástrojů a počtu služeb). Služby jsou jen v tabulkách cookies a v dataLayer.
        foreach ($this->services() as $service) {
            $cat = $service['category'];
            $categories[$cat]['enabled'] ??= false;
            foreach ($service['clear'] as $re) {
                $categories[$cat]['autoClear']['cookies'][] = ['name' => $re];
            }
        }
        // Pořadí kategorií podle categories().
        $categories = array_replace(array_flip($this->categories()), $categories);

        return [
            'revision' => $this->revision(),
            'hideFromBots' => (bool) ($cfg['hide_from_bots'] ?? true),
            'cookie' => [
                'name' => $this->cookieName(),
                'expiresAfterDays' => max(1, (int) ($cookie['expires_after_days'] ?? 182)),
                'sameSite' => 'Lax',
            ],
            'guiOptions' => [
                'consentModal' => [
                    'layout' => (string) ($gui['consent_layout'] ?? 'box'),
                    'position' => (string) ($gui['consent_position'] ?? 'bottom right'),
                    'equalWeightButtons' => $equal,
                    'flipButtons' => $flip,
                ],
                'preferencesModal' => [
                    'layout' => (string) ($gui['preferences_layout'] ?? 'box'),
                    'equalWeightButtons' => $equal,
                    'flipButtons' => $flip,
                ],
            ],
            'categories' => $categories,
            // Domény navíc, na kterých JS při odvolání souhlasu maže cookies (cookie.clear_domains).
            'clearDomains' => array_values(array_filter(array_map(
                static fn ($d): string => trim((string) $d),
                (array) ($cookie['clear_domains'] ?? [])
            ))),
            'consentMap' => self::CONSENT_MAP,
            'servicesByCategory' => $this->servicesByCategory(),
            'language' => [
                'default' => $lang,
                'translations' => [$lang => $this->translation($lang)],
            ],
        ];
    }

    /**
     * Texty lišty v jazyce $lang složené z languages.yaml, služeb a přepisů z Adminu.
     *
     * @return array<string, mixed>
     */
    public function translation(string $lang): array
    {
        $t = (array) $this->text($lang, 'TRANSLATION', []);
        if (!$t) {
            return [];
        }

        foreach ((array) $this->config->get('plugins.cookies-consent.texts', []) as $override) {
            if (strtolower(trim((string) ($override['lang'] ?? ''))) !== strtolower($lang)) {
                continue;
            }
            foreach (['consent_title' => 'title', 'consent_description' => 'description'] as $from => $to) {
                if (trim((string) ($override[$from] ?? '')) !== '') {
                    $t['consentModal'][$to] = (string) $override[$from];
                }
            }
        }

        $headers = (array) $this->text($lang, 'TABLE_HEADERS', []);
        $table = static fn (string $caption, array $rows): array => [
            'caption' => $caption,
            'headers' => $headers,
            'body' => array_values($rows),
        ];

        $sections = [];
        $intro = (array) $this->text($lang, 'SECTION_INTRO', []);
        if ($intro) {
            $sections[] = $intro;
        }

        $necessary = (array) $this->text($lang, 'SECTION_NECESSARY', []);
        $sections[] = [
            'title' => (string) ($necessary['title'] ?? ''),
            'description' => (string) ($necessary['description'] ?? ''),
            'linkedCategory' => 'necessary',
            'cookieTable' => $table((string) ($necessary['title'] ?? ''), $this->rows((array) ($necessary['cookies'] ?? []))),
        ];

        $services = $this->services();
        foreach (array_slice($this->categories(), 1) as $category) {
            $text = (array) $this->text($lang, 'CATEGORY.' . $category, []);
            $rows = [];
            foreach ($services as $key => $service) {
                if ($service['category'] === $category) {
                    array_push($rows, ...$this->serviceRows($key, $service, $lang));
                }
            }
            $section = [
                'title' => (string) ($text['title'] ?? $category),
                'description' => (string) ($text['description'] ?? ''),
                'linkedCategory' => $category,
            ];
            if ($rows) {
                $section['cookieTable'] = $table($section['title'], $rows);
            }
            $sections[] = $section;
        }

        $links = $this->links($lang);
        $more = (array) $this->text($lang, 'SECTION_MORE', []);
        if ($more && $links['{contact_link}'] !== '') {
            $sections[] = $more;
        }

        $t['preferencesModal']['sections'] = $sections;

        array_walk_recursive($t, static function (&$value) use ($links): void {
            if (is_string($value)) {
                $value = trim(strtr($value, $links));
            }
        });

        return $t;
    }

    /**
     * Řádky tabulky cookies pro službu: popis „Služba: …“.
     *
     * @return array<int, array<string, string>>
     */
    protected function serviceRows(string $key, array $service, string $lang): array
    {
        if ($service['custom'] !== null) {
            $desc = trim((string) ($service['custom']['description'] ?? ''));
            $rows = array_map(static fn ($c): array => [
                'name' => (string) ($c['name'] ?? ''),
                'domain' => (string) ($c['domain'] ?? ''),
                'expiration' => (string) ($c['expiration'] ?? ''),
                'desc' => $desc,
            ], (array) ($service['custom']['cookies'] ?? []));
        } else {
            $rows = (array) ($this->text($lang, 'SERVICES.' . $key, [])['cookies'] ?? []);
        }

        return array_map(static function (array $row) use ($service): array {
            $desc = trim((string) ($row['desc'] ?? ''));
            $row['desc'] = $service['label'] . ($desc !== '' ? ': ' . $desc : '');

            return $row;
        }, $this->rows($rows));
    }

    /**
     * Normalizuje řádky tabulky cookies (všechny buňky jako text, HTML escapované).
     *
     * @return array<int, array<string, string>>
     */
    protected function rows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || trim((string) ($row['name'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'name' => htmlspecialchars((string) $row['name'], ENT_QUOTES),
                'domain' => htmlspecialchars((string) ($row['domain'] ?? ''), ENT_QUOTES),
                'expiration' => htmlspecialchars((string) ($row['expiration'] ?? ''), ENT_QUOTES),
                'desc' => htmlspecialchars((string) ($row['desc'] ?? ''), ENT_QUOTES),
            ];
        }

        return $out;
    }

    /**
     * Překlad PLUGIN_COOKIES_CONSENT.<key> v jazyce $lang, s náhradou výchozí jazyk webu → en.
     */
    protected function text(string $lang, string $key, mixed $default = null): mixed
    {
        $language = $this->grav['language'];
        foreach (array_unique(array_filter([$lang, $language->getDefault() ?: null, 'en'])) as $candidate) {
            $value = $language->getTranslation($candidate, 'PLUGIN_COOKIES_CONSENT.' . $key, true);
            if ($value !== null && $value !== 'PLUGIN_COOKIES_CONSENT.' . $key) {
                return $value;
            }
        }

        return $default;
    }

    /**
     * Zástupné symboly v textech: {privacy_link}, {contact_link}.
     *
     * @return array<string, string>
     */
    protected function links(string $lang): array
    {
        $privacyUrl = trim((string) $this->config->get('plugins.cookies-consent.privacy_url', ''));
        $email = trim((string) $this->config->get('plugins.cookies-consent.contact_email', ''));

        $privacy = '';
        if ($privacyUrl !== '' && preg_match('#^(https?:)?/#i', $privacyUrl)) {
            // Otevírá se v novém okně; upozornění je součástí přístupného jména (WCAG G201).
            // Odkaz na jiný host navíc ohlásí, že vede na externí web.
            $label = (string) $this->text($lang, 'PRIVACY_LINK', '');
            $host = strtolower((string) parse_url($privacyUrl, PHP_URL_HOST));
            $external = $host !== '' && $host !== strtolower((string) $this->grav['uri']->host());
            $hint = (string) $this->text($lang, $external ? 'EXTERNAL_NEW_WINDOW' : 'NEW_WINDOW', '');
            $privacy = sprintf(
                '<a href="%s" target="_blank" rel="noopener" aria-label="%s">%s</a>',
                htmlspecialchars($privacyUrl, ENT_QUOTES),
                htmlspecialchars(trim($label . ' ' . $hint), ENT_QUOTES),
                htmlspecialchars($label, ENT_QUOTES)
            );
        }

        $contact = '';
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $contact = sprintf('<a href="mailto:%1$s">%1$s</a>', htmlspecialchars($email, ENT_QUOTES));
        }

        return ['{privacy_link}' => $privacy, '{contact_link}' => $contact];
    }

    public function cookieName(): string
    {
        $name = (string) $this->config->get('plugins.cookies-consent.cookie.name', 'cc_cookie');

        return preg_match('/^[A-Za-z0-9_-]+$/', $name) ? $name : 'cc_cookie';
    }

    public function revision(): int
    {
        return max(0, (int) $this->config->get('plugins.cookies-consent.revision', 0));
    }

    public function activeLanguage(): string
    {
        $language = $this->grav['language'];

        return (string) ($language->getActive() ?: $language->getDefault() ?: 'en');
    }

    /**
     * Veřejná stránka webu? (ne Admin 2, ne API)
     */
    public function isFrontendRequest(): bool
    {
        if ($this->isAdmin()) {
            return false;
        }

        $route = (string) $this->grav['uri']->route();
        foreach (['admin2' => '/admin', 'api' => '/api'] as $plugin => $fallback) {
            if (!$this->config->get("plugins.{$plugin}.enabled", false)) {
                continue;
            }
            $prefix = rtrim((string) $this->config->get("plugins.{$plugin}.route", $fallback), '/');
            if ($prefix !== '' && ($route === $prefix || str_starts_with($route, $prefix . '/'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * JSON bezpečný uvnitř <script> (žádné </script>, <!--).
     */
    protected function json(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }
}
