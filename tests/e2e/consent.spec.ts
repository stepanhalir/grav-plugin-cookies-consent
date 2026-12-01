import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import {
  ANALYTICS, MARKETING, NECESSARY, MINIMAL,
  consentDefault, consentDialog, cookieNames, dataLayer, isCommand, preferencesDialog, stubGtm, waitForUpdate,
} from './helpers';

test.describe('první návštěva', () => {
  test('consent default je denied a nastaví se před GTM', async ({ page }) => {
    const gtm = await stubGtm(page);
    await page.goto('/cs');

    const def = await consentDefault(page);
    for (const s of [...ANALYTICS, ...MARKETING]) expect(def[s], s).toBe('denied');
    for (const s of NECESSARY) expect(def[s], s).toBe('granted');
    expect(def.wait_for_update).toBe(500);

    const dl = await dataLayer(page);
    const iDefault = dl.findIndex((e) => isCommand(e, 'consent', 'default'));
    const iGtm = dl.findIndex((e) => !Array.isArray(e) && (e as Record<string, unknown>).event === 'gtm.js');
    expect(iDefault).toBeGreaterThanOrEqual(0);
    expect(iGtm).toBeGreaterThan(iDefault);
    expect(dl).toContainEqual({ consent_known: false, consent_categories: [], consent_services: [] });

    // Ve zdrojovém HTML jsou skripty pluginu první v <head>, hned za <meta charset>
    // (v DOM před ně loader GTM vloží <script src=gtm.js>).
    const html = await (await page.request.get('/cs')).text();
    const head = html.slice(0, html.indexOf('</head>'));
    const tags = [...head.matchAll(/<(?:meta charset|script|link)[^>]*>/g)].slice(0, 4).map(([tag]) =>
      tag.match(/data-cookies-consent="(\w+)"/)?.[1] ?? tag.match(/^<(meta charset|script|link)/)![1]);
    expect(tags).toEqual(['meta charset', 'consent', 'gtm', 'config']);

    await expect.poll(() => gtm.length).toBeGreaterThan(0);
    expect(gtm[0]).toContain('id=GTM-TEST123');
    await expect(consentDialog(page)).toBeVisible();
  });

  test('lišta má texty, odkaz na zásady a stejně výrazná tlačítka', async ({ page }) => {
    await stubGtm(page);
    await page.goto('/cs');
    const bar = consentDialog(page);
    await expect(bar.getByRole('heading', { name: 'Nastavení soukromí' })).toBeVisible();
    const privacy = bar.getByRole('link', { name: 'Zásady ochrany osobních údajů (externí web, otevře se v novém okně)' });
    await expect(privacy).toHaveAttribute('href', 'https://example.org/privacy');
    await expect(privacy).toHaveAttribute('target', '_blank');
    await expect(privacy).toHaveAttribute('rel', 'noopener');
    const accept = bar.getByRole('button', { name: 'Přijmout vše' });
    const reject = bar.getByRole('button', { name: 'Odmítnout' });
    await expect(accept).toBeVisible();
    await expect(reject).toBeVisible();
    const bg = (l: typeof accept) => l.evaluate((el) => getComputedStyle(el).backgroundColor);
    expect(await bg(reject)).toBe(await bg(accept));
  });
});

test.describe('rozhodnutí návštěvníka', () => {
  test('Přijmout vše: update granted, událost se službami, po načtení default granted', async ({ page }) => {
    await stubGtm(page);
    await page.goto('/cs');
    await consentDialog(page).getByRole('button', { name: 'Přijmout vše' }).click();

    const { event, update } = await waitForUpdate(page);
    for (const s of [...ANALYTICS, ...MARKETING, ...NECESSARY]) expect(update?.[s], s).toBe('granted');
    expect(event).toMatchObject({
      consent_trigger: 'first',
      consent_known: true,
      consent_categories: ['necessary', 'analytics', 'marketing'],
      consent_services: ['ga4', 'google_ads'],
    });
    await expect(consentDialog(page)).toBeHidden();
    expect(await cookieNames(page)).toContain('cc_cookie');

    await page.goto('/de');
    const def = await consentDefault(page);
    for (const s of [...ANALYTICS, ...MARKETING]) expect(def[s], s).toBe('granted');
    expect(def.wait_for_update).toBeUndefined();
    expect(await dataLayer(page)).toContainEqual({
      consent_known: true,
      consent_categories: ['necessary', 'analytics', 'marketing'],
      consent_services: ['ga4', 'google_ads'],
    });
    const stored = await waitForUpdate(page);
    expect(stored.event.consent_trigger).toBe('stored');
    await expect(consentDialog(page)).toBeHidden();
  });

  test('Odmítnout: denied a smazání analytických a marketingových cookies', async ({ page, context }) => {
    await stubGtm(page);
    await context.addCookies([
      { name: '_ga', value: 'GA1.1.1', domain: '127.0.0.1', path: '/' },
      { name: '_ga_TEST', value: 'GS1', domain: '127.0.0.1', path: '/' },
      { name: '_gcl_au', value: '1.1', domain: '127.0.0.1', path: '/' },
      { name: 'necessary_other', value: '1', domain: '127.0.0.1', path: '/' },
    ]);
    await page.goto('/cs');
    await consentDialog(page).getByRole('button', { name: 'Odmítnout' }).click();

    const { event, update } = await waitForUpdate(page);
    for (const s of [...ANALYTICS, ...MARKETING]) expect(update?.[s], s).toBe('denied');
    for (const s of NECESSARY) expect(update?.[s], s).toBe('granted');
    expect(event).toMatchObject({ consent_trigger: 'first', consent_categories: ['necessary'], consent_services: [] });

    await expect.poll(() => cookieNames(page)).not.toContain('_ga');
    const names = await cookieNames(page);
    expect(names).not.toContain('_ga_TEST');
    expect(names).not.toContain('_gcl_au');
    expect(names).toContain('necessary_other');
  });

  test('Podrobné nastavení: jen statistika', async ({ page }) => {
    await stubGtm(page);
    await page.goto('/cs');
    await consentDialog(page).getByRole('button', { name: 'Podrobné nastavení' }).click();
    const pm = preferencesDialog(page);
    await expect(pm).toBeVisible();
    // Souhlas jen po kategoriích: jeden přepínač na kategorii, žádné přepínače služeb ani jejich počet.
    await expect(pm.getByRole('checkbox')).toHaveCount(3);
    await expect(pm.locator('.pm__badge')).toHaveCount(0);
    await expect(pm.locator('.pm__service')).toHaveCount(0);
    await pm.getByRole('checkbox', { name: /Statistické cookies/ }).check({ force: true });
    await pm.getByRole('button', { name: 'Uložit nastavení' }).click();

    const { event, update } = await waitForUpdate(page);
    expect(update?.analytics_storage).toBe('granted');
    for (const s of MARKETING) expect(update?.[s], s).toBe('denied');
    expect(event).toMatchObject({ consent_categories: ['necessary', 'analytics'], consent_services: ['ga4'] });
  });

  test('tlačítko v patičce otevře nastavení a změna pošle trigger change', async ({ page }) => {
    await stubGtm(page);
    await page.goto('/cs');
    await consentDialog(page).getByRole('button', { name: 'Odmítnout' }).click();
    await waitForUpdate(page, 1);

    const settings = page.getByRole('contentinfo').getByRole('button', { name: 'Nastavení cookies' });
    await expect(settings).toBeVisible();
    await settings.click();
    const pm = preferencesDialog(page);
    await expect(pm).toBeVisible();
    await pm.getByRole('button', { name: 'Přijmout vše' }).click();

    const { event } = await waitForUpdate(page, 2);
    expect(event).toMatchObject({ consent_trigger: 'change', consent_services: ['ga4', 'google_ads'] });
  });
});

test.describe('ovládání a přístupnost', () => {
  test('klávesnice: focus zůstane v nastavení, Esc ho zavře a vrátí focus', async ({ page, browserName }) => {
    await stubGtm(page);
    await page.goto('/cs');
    await consentDialog(page).getByRole('button', { name: 'Odmítnout' }).click();
    await waitForUpdate(page);

    const settings = page.getByRole('contentinfo').getByRole('button', { name: 'Nastavení cookies' });
    await settings.focus();
    await page.keyboard.press('Enter');
    const pm = preferencesDialog(page);
    await expect(pm).toBeVisible();
    await expect(pm).toHaveAttribute('aria-modal', 'true');
    // Knihovna přesune focus do okna až po animaci otevření.
    await expect.poll(() => page.evaluate(() => !!document.activeElement?.closest('#cc-main'))).toBe(true);

    // WebKit na macOS/Windows bez „Full Keyboard Access“ přeskakuje tlačítka tabulátorem; Alt+Tab je ekvivalent.
    const tab = browserName === 'webkit' ? 'Alt+Tab' : 'Tab';
    for (let i = 0; i < 15; i++) {
      await page.keyboard.press(tab);
      expect(await page.evaluate(() => !!document.activeElement?.closest('#cc-main')), `Tab ${i + 1}`).toBe(true);
    }

    await page.keyboard.press('Escape');
    await expect(pm).toBeHidden();
    await expect(settings).toBeFocused();
  });

  test('axe: lišta a podrobné nastavení bez porušení WCAG 2.2 AA', async ({ page }) => {
    await stubGtm(page);
    await page.goto('/cs');
    await expect(consentDialog(page)).toBeVisible();
    const axe = () => new AxeBuilder({ page }).include('#cc-main').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']);
    expect((await axe().analyze()).violations).toEqual([]);

    await consentDialog(page).getByRole('button', { name: 'Podrobné nastavení' }).click();
    await expect(preferencesDialog(page)).toBeVisible();
    // Rozbalit sekce s tabulkami cookies.
    for (const b of await preferencesDialog(page).locator('button.pm__section-title').all()) await b.click();
    expect((await axe().analyze()).violations).toEqual([]);
  });

  for (const width of [375, 768, 1280]) {
    test(`šířka ${width} px: lišta se vejde a tlačítka mají min. 44 px`, async ({ page }) => {
      await page.setViewportSize({ width, height: 800 });
      await stubGtm(page);
      await page.goto('/cs');
      const bar = consentDialog(page);
      await expect(bar).toBeVisible();
      await expect(bar).toBeInViewport({ ratio: 1 });
      for (const button of await bar.getByRole('button').all()) {
        const box = await button.boundingBox();
        expect(box!.height).toBeGreaterThanOrEqual(44);
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    });
  }

  test('prefers-reduced-motion: lišta bez animace', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await stubGtm(page);
    await page.goto('/cs');
    await expect(consentDialog(page)).toBeVisible();
    const duration = await page.locator('#cc-main').evaluate((el) => getComputedStyle(el).getPropertyValue('--cc-modal-transition-duration').trim());
    expect(duration).toBe('0s');
  });
});

test.describe('jazyky', () => {
  test('němčina: texty lišty a tlačítka v patičce', async ({ page }) => {
    await stubGtm(page);
    await page.goto('/de');
    await expect(consentDialog(page).getByRole('heading', { name: 'Datenschutzeinstellungen' })).toBeVisible();
    await consentDialog(page).getByRole('button', { name: 'Ablehnen' }).click();
    await waitForUpdate(page);
    await expect(page.getByRole('contentinfo').getByRole('button', { name: 'Cookie-Einstellungen' })).toBeVisible();
  });
});

test.describe('bez JavaScriptu', () => {
  test.use({ javaScriptEnabled: false });

  test('žádná lišta, žádný GTM, tlačítko v patičce skryté', async ({ page }) => {
    const gtm = await stubGtm(page);
    await page.goto('/cs');
    await expect(page.locator('#cc-main')).toHaveCount(0);
    await expect(page.locator('footer [data-cc="show-preferencesModal"]')).toBeHidden();
    expect(gtm).toEqual([]);
  });
});

test.describe('web bez GTM a jen s GA4', () => {
  test.use({ baseURL: MINIMAL });

  test('lišta funguje, GTM se nevkládá, chybí marketingová kategorie', async ({ page }) => {
    const gtm = await stubGtm(page);
    await page.goto('/cs');
    expect(await page.locator('script[data-cookies-consent="gtm"]').count()).toBe(0);
    await consentDialog(page).getByRole('button', { name: 'Podrobné nastavení' }).click();
    const pm = preferencesDialog(page);
    await expect(pm.getByRole('checkbox', { name: /Statistické cookies/ })).toBeAttached();
    await expect(pm.getByRole('checkbox', { name: /Marketingové cookies/ })).toHaveCount(0);
    // Bez kontaktu není sekce „Více informací“, bez URL zásad žádný odkaz.
    await expect(pm.getByText('Více informací')).toHaveCount(0);
    await pm.getByRole('button', { name: 'Přijmout vše' }).click();
    const { update, event } = await waitForUpdate(page);
    expect(update?.analytics_storage).toBe('granted');
    for (const s of MARKETING) expect(update?.[s], s).toBe('denied');
    expect(event).toMatchObject({ consent_categories: ['necessary', 'analytics'], consent_services: ['ga4'] });
    expect(gtm).toEqual([]);
  });
});

test('Admin a API: plugin nic nevkládá', async ({ request }) => {
  for (const url of ['/admin', '/api/v1/ping']) {
    const body = await (await request.get(url)).text();
    expect(body, url).not.toContain('data-cookies-consent');
  }
});

test.describe('produkční spojování CSS/JS', () => {
  test.skip(!process.env.E2E_PIPELINE, 'Jen v režimu npm run test:e2e:pipeline (prostředí full-pipeline).');

  test('plugin běží ze spojeného a minifikovaného souboru', async ({ request }) => {
    const html = await (await request.get('/cs')).text();
    expect(html).not.toContain('cookieconsent.umd.js');
    expect(html).not.toContain('assets/cookies-consent.js');
    const js = html.match(/<script src="(\/assets\/[0-9a-f]+\.js)"/)?.[1];
    expect(js, 'spojený JS v /assets').toBeTruthy();
    const bundle = await (await request.get(js!)).text();
    expect(bundle).toContain('cookies-consent-config');
    expect(bundle).toContain('show-preferencesModal');
  });
});
