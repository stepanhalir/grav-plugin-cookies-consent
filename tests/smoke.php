<?php

declare(strict_types=1);

/**
 * Kontrola pluginu Cookies Consent:
 *
 *     php tests/smoke.php                              plugin leží v user/plugins/cookies-consent Gravu
 *     GRAV_ROOT=/cesta/ke/gravu php tests/smoke.php    samostatný repozitář
 *
 * Plugin v GRAV_ROOT musí být tento repozitář (junction/symlink) nebo jeho přesná kopie.
 *
 * Nabootuje Grav jako webový požadavek GET /cs (výstup zahodí) a ověří serverovou část:
 * validaci ID GTM, rozpoznání Adminu/API, sestavení konfigurace lišty pro všechny jazyky webu,
 * dosazení odkazů a přepisy textů z configu. Nic neukládá (config se mění jen v paměti).
 *
 * Exit kód: 0 = vše v pořádku, 1 = některá kontrola selhala, 2 = test nešlo spustit.
 */

if (PHP_SAPI !== 'cli') {
    exit("Spouští se jen z příkazové řádky.\n");
}

error_reporting(E_ALL & ~E_DEPRECATED);

$root = str_replace('\\', '/', (string) (getenv('GRAV_ROOT') ?: dirname(__DIR__, 4)));
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Kořen Gravu nenalezen: {$root} (nastavte GRAV_ROOT)\n");
    exit(2);
}

// Grav načte plugin ze své složky user/plugins; musí to být tento kód.
$installed = $root . '/user/plugins/cookies-consent';
if (realpath($installed) !== realpath(dirname(__DIR__))) {
    $files = ['cookies-consent.php', 'cookies-consent.yaml', 'blueprints.yaml', 'languages.yaml', 'assets/cookies-consent.js', 'assets/cookies-consent.css'];
    foreach ($files as $file) {
        if (@md5_file($installed . '/' . $file) !== md5_file(dirname(__DIR__) . '/' . $file)) {
            fwrite(STDERR, "Plugin v {$installed} se liší od testovaného kódu ({$file}). Propojte složku s repozitářem (junction/symlink) nebo ji zkopírujte.\n");
            exit(2);
        }
    }
}

chdir($root);
$_SERVER = [
    'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '8080', 'HTTP_HOST' => 'localhost:8080',
    'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/cs', 'QUERY_STRING' => '',
    'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $root . '/index.php', 'PHP_SELF' => '/index.php',
    'DOCUMENT_ROOT' => $root, 'REMOTE_ADDR' => '127.0.0.1', 'SERVER_PROTOCOL' => 'HTTP/1.1',
    'HTTP_ACCEPT' => 'text/html', 'REQUEST_TIME' => time(), 'REQUEST_TIME_FLOAT' => microtime(true),
];
define('GRAV_REQUEST_TIME', microtime(true));
$autoload = require $root . '/vendor/autoload.php';
date_default_timezone_set(@date_default_timezone_get());
mb_internal_encoding('UTF-8');

$grav = \Grav\Common\Grav::instance(['loader' => $autoload]);
ob_start();
try {
    $grav->process();
} catch (\Throwable $e) {
    ob_end_clean();
    fwrite(STDERR, 'Start Gravu selhal: ' . $e->getMessage() . "\n");
    exit(2);
}
$html = (string) ob_get_clean();

$failed = 0;
$passed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo $ok ? "  \033[32m✔\033[0m {$name}\n" : "  \033[31m✘\033[0m {$name}" . ($detail !== '' ? "\n      {$detail}" : '') . "\n";
}

function section(string $title): void
{
    echo "\n\033[1m{$title}\033[0m\n";
}

/** @var \Grav\Plugin\CookiesConsentPlugin|null $plugin */
$plugin = $grav['plugins']->getPlugin('cookies-consent');
if (!$plugin instanceof \Grav\Plugin\CookiesConsentPlugin) {
    fwrite(STDERR, "Plugin cookies-consent není načtený (enabled: false?).\n");
    exit(2);
}
$config = $grav['config'];
$original = $config->get('plugins.cookies-consent');

section('ID kontejneru GTM');
foreach (['GTM-ABC1234' => 'GTM-ABC1234', ' gtm-abc1234 ' => 'GTM-ABC1234', '' => null, 'GTM-' => null,
          'G-ABC1234' => null, "GTM-ABC');alert(1);//" => null] as $input => $expected) {
    $config->set('plugins.cookies-consent.gtm_id', $input);
    check(sprintf('%s → %s', var_export($input, true), var_export($expected, true)), $plugin->gtmId() === $expected);
}

section('Rozpoznání veřejné stránky');
check('GET /cs je veřejná stránka', $plugin->isFrontendRequest());

section('Služby a kategorie');
$config->set('plugins.cookies-consent', $original);
$config->set('plugins.cookies-consent.services', ['ga4' => true, 'clarity' => false, 'google_ads' => false, 'meta_pixel' => false]);
$config->set('plugins.cookies-consent.custom_services', []);
check('jen GA4 → kategorie necessary, analytics', $plugin->categories() === ['necessary', 'analytics'], json_encode($plugin->categories()));
$config->set('plugins.cookies-consent.services', ['ga4', 'meta_pixel', 'neznama']);
check('seznam klíčů (ruční config), neznámá služba ignorována', array_keys($plugin->services()) === ['ga4', 'meta_pixel']);
check('GA4 + Meta → všechny kategorie', $plugin->categories() === ['necessary', 'analytics', 'marketing']);
$config->set('plugins.cookies-consent.services', []);
check('žádná služba → jen necessary', $plugin->categories() === ['necessary']);
$config->set('plugins.cookies-consent.custom_services', [
    ['key' => 'hotjar', 'name' => 'Hotjar', 'category' => 'analytics', 'description' => 'Mapy <b>kliknutí</b>',
     'cookies' => [['name' => '_hjSessionUser_*', 'expiration' => '1 rok'], ['name' => 'x', 'domain' => 'hotjar.com']]],
    ['key' => 'Spatny klic', 'name' => 'X', 'category' => 'analytics'],
    ['key' => 'jina', 'name' => 'Y', 'category' => 'necessary'],
]);
$s = $plugin->services();
check('vlastní služba přijata, neplatné odmítnuty', array_keys($s) === ['hotjar'], json_encode(array_keys($s)));
check('vlastní služba: maže jen cookies první strany, * → .*', ($s['hotjar']['clear'] ?? null) === ['^_hjSessionUser_.*$'], json_encode($s['hotjar']['clear'] ?? null));
$c = $plugin->clientConfig('cs');
check('vlastní služba v servicesByCategory.analytics', ($c['servicesByCategory']['analytics'] ?? null) === ['hotjar'], json_encode($c['servicesByCategory'] ?? null));
check('kategorie bez services (žádné přepínače služeb v liště)', !isset($c['categories']['analytics']['services']));
$sections = $c['language']['translations']['cs']['preferencesModal']['sections'];
$rows = end($sections)['cookieTable']['body'] ?? [];
check('popis vlastní služby escapovaný a s názvem služby', ($rows[0]['desc'] ?? '') === 'Hotjar: Mapy &lt;b&gt;kliknutí&lt;/b&gt;', json_encode($rows[0] ?? null, JSON_UNESCAPED_UNICODE));
$config->set('plugins.cookies-consent.custom_services', []);

section('Konfigurace lišty pro jazyky webu');
$config->set('plugins.cookies-consent.services', array_fill_keys(array_keys(\Grav\Plugin\CookiesConsentPlugin::SERVICE_CATALOG), true));
$config->set('plugins.cookies-consent.privacy_url', '');
$config->set('plugins.cookies-consent.contact_email', '');
$languages = $grav['language']->getLanguages() ?: ['cs'];
foreach (array_unique(array_merge($languages, ['en'])) as $lang) {
    $c = $plugin->clientConfig($lang);
    $t = $c['language']['translations'][$lang] ?? [];
    check("{$lang}: má consentModal i preferencesModal", !empty($t['consentModal']['title']) && !empty($t['preferencesModal']['title']));
    $linked = array_values(array_filter(array_column($t['preferencesModal']['sections'] ?? [], 'linkedCategory')));
    check("{$lang}: sekce pro všechny kategorie", $linked === ['necessary', 'analytics', 'marketing'], json_encode($linked));
    $json = json_encode($t, JSON_UNESCAPED_UNICODE);
    check("{$lang}: žádný nedosazený {zástupný symbol}", !preg_match('/\{(privacy|contact)_link\}/', $json));
    check("{$lang}: bez kontaktu chybí sekce „Více informací“", count($t['preferencesModal']['sections']) === 4);
    check("{$lang}: bez URL zásad prázdná patička", ($t['consentModal']['footer'] ?? '') === '');
    $missing = [];
    foreach (\Grav\Plugin\CookiesConsentPlugin::SERVICE_CATALOG as $key => $service) {
        if (!str_contains($json, $service['label'] . ': ')) {
            $missing[] = $key;
        }
    }
    check("{$lang}: tabulky cookies pro všechny služby katalogu", !$missing, implode(', ', $missing));
}

section('Odkazy a přepisy z configu');
$config->set('plugins.cookies-consent.privacy_url', 'https://example.org/gdpr?a=1&b="x"');
$config->set('plugins.cookies-consent.contact_email', 'info@example.org');
$config->set('plugins.cookies-consent.texts', [['lang' => 'cs', 'consent_title' => 'Vlastní titulek', 'consent_description' => '']]);
$t = $plugin->clientConfig('cs')['language']['translations']['cs'];
check('patička obsahuje escapovaný odkaz na zásady', str_contains($t['consentModal']['footer'], 'href="https://example.org/gdpr?a=1&amp;b=&quot;x&quot;"'), $t['consentModal']['footer']);
check('odkaz na zásady v novém okně s rel a upozorněním', str_contains($t['consentModal']['footer'], 'target="_blank" rel="noopener" aria-label="Zásady ochrany osobních údajů (externí web, otevře se v novém okně)"'), $t['consentModal']['footer']);
check('sekce „Více informací“ s mailto', str_contains(end($t['preferencesModal']['sections'])['description'], 'mailto:info@example.org'));
check('přepsaný titulek', $t['consentModal']['title'] === 'Vlastní titulek');
check('prázdný přepis popisu ponechá výchozí', $t['consentModal']['description'] !== '');
$config->set('plugins.cookies-consent.texts', [['lang' => ' CS ', 'consent_title' => 'Velkými', 'consent_description' => 'Popis']]);
$t = $plugin->clientConfig('cs')['language']['translations']['cs'];
check('kód jazyka v přepisu nezávisí na velikosti písmen', $t['consentModal']['title'] === 'Velkými' && $t['consentModal']['description'] === 'Popis');
$config->set('plugins.cookies-consent.texts', [['lang' => 'cs', 'consent_title' => 'Vlastní titulek', 'consent_description' => '']]);
$config->set('plugins.cookies-consent.privacy_url', '/zasady');
$t = $plugin->clientConfig('cs')['language']['translations']['cs'];
check('relativní URL zásad: bez „externí web“', str_contains($t['consentModal']['footer'], 'aria-label="Zásady ochrany osobních údajů (otevře se v novém okně)"'), $t['consentModal']['footer']);
$config->set('plugins.cookies-consent.privacy_url', 'javascript:alert(1)');
$t = $plugin->clientConfig('cs')['language']['translations']['cs'];
check('URL javascript: se nepoužije', $t['consentModal']['footer'] === '');

section('Mapování Consent Mode');
$signals = array_merge(...array_values(\Grav\Plugin\CookiesConsentPlugin::CONSENT_MAP));
check('7 signálů Consent Mode v2, každý jednou', count($signals) === 7 && count(array_unique($signals)) === 7);
check('analytics_storage jen pod analytics', \Grav\Plugin\CookiesConsentPlugin::CONSENT_MAP['analytics'] === ['analytics_storage']);

section('Vložení do HTML');
$config->set('plugins.cookies-consent', $original);
$config->set('plugins.cookies-consent.services', ['ga4' => true]);
$config->set('plugins.cookies-consent.gtm_id', 'GTM-TEST123');
$config->set('plugins.cookies-consent.noscript_iframe', false);
$doc = "<!DOCTYPE html>\n<html lang=\"cs\"><head>\n<meta charset=\"utf-8\">\n<title>T</title><script src=\"x.js\"></script></head><body class=\"a\"><p>x</p></body></html>";
$out = $plugin->inject($doc, 'cs');
$pos = [
    strpos($out, '<meta charset'),
    strpos($out, 'data-cookies-consent="consent"'),
    strpos($out, 'data-cookies-consent="gtm"'),
    strpos($out, 'id="cookies-consent-config"'),
    strpos($out, 'x.js'),
];
$sorted = $pos;
sort($sorted);
check('pořadí: charset → consent default → GTM → config → ostatní skripty', !in_array(false, $pos, true) && $pos === $sorted, json_encode($pos));
check('consent default před načtením gtm.js', strpos($out, "gtag('consent','default'") < strpos($out, 'gtm.js?id='));
check('GTM s ID z configu', str_contains($out, '"GTM-TEST123"'));
check('bez noscript iframe (výchozí)', !str_contains($out, 'ns.html'));
check('druhé vložení nic nezmění', $plugin->inject($out, 'cs') === $out);
check('obsah bez <head> beze změny', $plugin->inject('{"a":1}', 'cs') === '{"a":1}');
preg_match('#id="cookies-consent-config" data-cookies-consent="config">(.*?)</script>#s', $out, $m);
$parsed = json_decode($m[1] ?? '', true);
check('JSON konfigurace jde načíst', is_array($parsed) && ($parsed['servicesByCategory']['analytics'] ?? null) === ['ga4'] && isset($parsed['categories']['analytics']['autoClear']));
$config->set('plugins.cookies-consent.noscript_iframe', true);
$out = $plugin->inject($doc, 'cs');
check('noscript iframe hned za <body>', str_contains($out, "<body class=\"a\">\n<noscript data-cookies-consent=\"noscript\"><iframe src=\"https://www.googletagmanager.com/ns.html?id=GTM-TEST123\""));
$config->set('plugins.cookies-consent.gtm_id', '');
$out = $plugin->inject($doc, 'cs');
check('bez ID: consent default a config ano, GTM ne', str_contains($out, 'data-cookies-consent="consent"') && !str_contains($out, 'googletagmanager') && str_contains($out, 'cookies-consent-config'));
check('vloženo do skutečné stránky /cs', str_contains($html, 'data-cookies-consent="consent"'));

section('Consent default v JavaScriptu (Node.js)');
$node = trim((string) strtok((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'), "\r\n"));
if ($node === '') {
    echo "  – přeskočeno: Node.js není nainstalovaný (stejné scénáře pokrývají Playwright testy)\n";
} else {
    $config->set('plugins.cookies-consent', $original);
    $config->set('plugins.cookies-consent.services', ['ga4' => true, 'google_ads' => true]);
    $config->set('plugins.cookies-consent.revision', 2);
    $config->set('plugins.cookies-consent.consent_mode.wait_for_update', 500);
    $js = $plugin->consentDefaultJs();
    $all = ['necessary', 'analytics', 'marketing'];
    $cases = [
        'bez cookie: vše denied kromě nezbytných, wait_for_update' => [
            null,
            ['analytics_storage' => 'denied', 'ad_storage' => 'denied', 'ad_user_data' => 'denied', 'ad_personalization' => 'denied',
             'personalization_storage' => 'denied', 'functionality_storage' => 'granted', 'security_storage' => 'granted', 'wait_for_update' => 500],
            [false, [], []],
        ],
        'souhlas jen se statistikou' => [
            ['categories' => ['necessary', 'analytics'], 'revision' => 2, 'services' => ['necessary' => [], 'analytics' => ['ga4'], 'marketing' => []]],
            ['analytics_storage' => 'granted', 'ad_storage' => 'denied', 'ad_user_data' => 'denied', 'personalization_storage' => 'denied', 'wait_for_update' => null],
            [true, ['necessary', 'analytics'], ['ga4']],
        ],
        'souhlas se vším' => [
            ['categories' => $all, 'revision' => 2, 'services' => ['necessary' => [], 'analytics' => ['ga4'], 'marketing' => ['google_ads']]],
            ['analytics_storage' => 'granted', 'ad_storage' => 'granted', 'ad_user_data' => 'granted', 'ad_personalization' => 'granted', 'personalization_storage' => 'granted'],
            [true, $all, ['ga4', 'google_ads']],
        ],
        'stará revize = jako bez souhlasu' => [
            ['categories' => $all, 'revision' => 1],
            ['analytics_storage' => 'denied', 'ad_storage' => 'denied', 'wait_for_update' => 500],
            [false, [], []],
        ],
        'poškozená cookie = jako bez souhlasu' => [
            '%7Bnope',
            ['analytics_storage' => 'denied'],
            [false, [], []],
        ],
        'nenabízená kategorie se ignoruje' => [
            ['categories' => ['necessary', 'analytics', 'evil'], 'revision' => 2],
            ['analytics_storage' => 'granted'],
            [true, ['necessary', 'analytics'], ['ga4']],
        ],
    ];
    foreach ($cases as $name => [$cookie, $expect, [$known, $cats, $svc]]) {
        $value = is_array($cookie) ? rawurlencode(json_encode($cookie)) : (string) $cookie;
        $cookieStr = 'other=1; ' . ($cookie === null ? '' : 'cc_cookie=' . $value . '; ') . 'x_cc_cookie=2';
        $script = 'var document={cookie:' . json_encode($cookieStr) . '};var window=globalThis;' . $js
            . ';process.stdout.write(JSON.stringify(window.dataLayer.map(function(e){return typeof e.length==="number"?Array.prototype.slice.call(e):e;})));';
        $file = tempnam(sys_get_temp_dir(), 'ccjs') . '.js';
        file_put_contents($file, $script);
        $result = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' 2>&1'), true);
        @unlink($file);
        $default = $result[0] ?? null;
        $ok = is_array($default) && ($default[0] ?? null) === 'consent' && ($default[1] ?? null) === 'default';
        foreach ($expect as $signal => $v) {
            $ok = $ok && (($default[2][$signal] ?? null) === $v);
        }
        $vars = is_array($result) ? end($result) : [];
        $ok = $ok && ($vars['consent_known'] ?? null) === $known && ($vars['consent_categories'] ?? null) === $cats
            && ($vars['consent_services'] ?? null) === $svc;
        check($name, $ok, json_encode($result));
    }
}

$config->set('plugins.cookies-consent', $original);

echo "\n" . ($failed ? "\033[31m{$failed} selhalo\033[0m, " : '') . "{$passed} v pořádku\n";
exit($failed ? 1 : 0);
