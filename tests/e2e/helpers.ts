import { expect, type Page } from '@playwright/test';

export const FULL = 'http://127.0.0.1:8091';
export const MINIMAL = 'http://127.0.0.1:8092';

/** Záznam z dataLayer: gtag() ukládá `arguments`, převedeme na pole. */
export type Entry = unknown[] | Record<string, unknown>;

export async function dataLayer(page: Page): Promise<Entry[]> {
  return page.evaluate(() =>
    ((window as unknown as { dataLayer?: unknown[] }).dataLayer ?? []).map((e) =>
      e && typeof (e as { length?: unknown }).length === 'number' && typeof e !== 'string'
        ? Array.from(e as ArrayLike<unknown>)
        : e,
    ),
  );
}

export const isCommand = (e: Entry, ...head: string[]): e is unknown[] =>
  Array.isArray(e) && head.every((h, i) => e[i] === h);

export const isEvent = (e: Entry, name: string): e is Record<string, unknown> =>
  !Array.isArray(e) && (e as Record<string, unknown>).event === name;

export async function consentDefault(page: Page): Promise<Record<string, unknown>> {
  const dl = await dataLayer(page);
  const entry = dl.find((e) => isCommand(e, 'consent', 'default')) as unknown[] | undefined;
  expect(entry, 'consent default v dataLayer').toBeTruthy();
  return entry![2] as Record<string, unknown>;
}

/** Počká na N-tou událost cookie_consent_update a vrátí ji i s předcházejícím consent update. */
export async function waitForUpdate(page: Page, count = 1) {
  await expect
    .poll(async () => (await dataLayer(page)).filter((e) => isEvent(e, 'cookie_consent_update')).length)
    .toBeGreaterThanOrEqual(count);
  const dl = await dataLayer(page);
  const events = dl.filter((e) => isEvent(e, 'cookie_consent_update')) as Record<string, unknown>[];
  const updates = dl.filter((e) => isCommand(e, 'consent', 'update')) as unknown[][];
  return {
    event: events[count - 1],
    update: updates[count - 1]?.[2] as Record<string, string> | undefined,
  };
}

/** GTM se nesmí doopravdy načíst: odpověď nahradíme prázdným skriptem a požadavky počítáme. */
export async function stubGtm(page: Page): Promise<string[]> {
  const requests: string[] = [];
  await page.route(/googletagmanager\.com/, (route) => {
    requests.push(route.request().url());
    return route.fulfill({ status: 200, contentType: 'application/javascript', body: 'window.__gtmStub = true;' });
  });
  return requests;
}

export async function cookieNames(page: Page): Promise<string[]> {
  return (await page.context().cookies()).map((c) => c.name);
}

export const consentDialog = (page: Page) => page.locator('#cc-main .cm');
export const preferencesDialog = (page: Page) => page.getByRole('dialog').filter({ has: page.locator('.pm__title') });

export const ANALYTICS = ['analytics_storage'];
export const MARKETING = ['ad_storage', 'ad_user_data', 'ad_personalization', 'personalization_storage'];
export const NECESSARY = ['functionality_storage', 'security_storage'];
