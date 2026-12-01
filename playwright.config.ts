import { defineConfig, devices } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

/**
 * E2E testy pluginu Cookies Consent.
 *
 * Testy běží proti Gravu, ve kterém je plugin nainstalovaný (výchozí: tři složky nad pluginem,
 * jinak proměnná GRAV_ROOT). Plugin v GRAV_ROOT/user/plugins/cookies-consent musí být tento
 * repozitář (junction/symlink) nebo jeho přesná kopie, jinak se testy nespustí.
 * Spustí dva vlastní PHP servery na portech, které nekolidují s vývojovým serverem webu (8081):
 *   8091  prostředí tests/e2e/env/full     – GTM, GA4 + Google Ads, odkaz na zásady, kontakt
 *   8092  prostředí tests/e2e/env/minimal  – bez GTM, jen GA4
 * Config se podstrčí přes GRAV_ENVIRONMENT_PATH, skutečný config webu zůstane beze změny.
 *
 * playwright.pipeline.config.ts (npm run test:e2e:pipeline): port 8091 použije prostředí full-pipeline,
 * tedy spojené a minifikované CSS/JS jako na produkci.
 *
 * Firefox: build od Playwrightu může Windows (Smart App Control) odmítnout spustit
 * („spawn UNKNOWN“ / Permission denied). Pak: npx playwright test --project=msedge --project=webkit
 */
const gravRoot = process.env.GRAV_ROOT ?? path.resolve(__dirname, '../../..');
if (!fs.existsSync(path.join(gravRoot, 'system/defines.php'))) {
  throw new Error(`Kořen Gravu nenalezen: ${gravRoot} (nastavte GRAV_ROOT)`);
}

// Grav načte plugin ze své složky user/plugins; musí to být tento kód.
const installed = path.join(gravRoot, 'user/plugins/cookies-consent');
if (!fs.existsSync(installed)) {
  throw new Error(`V ${gravRoot} chybí user/plugins/cookies-consent.`);
}
if (fs.realpathSync(installed) !== fs.realpathSync(__dirname)) {
  const runtime = ['cookies-consent.php', 'cookies-consent.yaml', 'blueprints.yaml', 'languages.yaml', 'assets/cookies-consent.js', 'assets/cookies-consent.css'];
  const read = (dir: string, file: string) =>
    fs.existsSync(path.join(dir, file)) ? fs.readFileSync(path.join(dir, file), 'utf8') : null;
  for (const file of runtime) {
    if (read(installed, file) !== read(__dirname, file)) {
      throw new Error(`Plugin v ${installed} se liší od testovaného kódu (${file}). Propojte složku s repozitářem (junction/symlink) nebo ji zkopírujte.`);
    }
  }
}
const envPath = (name: string) =>
  path.relative(gravRoot, path.resolve(__dirname, 'tests/e2e/env', name)).split(path.sep).join('/');

const server = (port: number, env: string) => ({
  command: `php -q -S 127.0.0.1:${port} -t . system/router.php`,
  cwd: gravRoot,
  url: `http://127.0.0.1:${port}/cs`,
  reuseExistingServer: false,
  timeout: 60_000,
  env: {
    GRAV_ENVIRONMENT: `cookies-consent-e2e-${env}`,
    GRAV_ENVIRONMENT_PATH: envPath(env),
  },
});

const FULL = 'http://127.0.0.1:8091';

export default defineConfig({
  testDir: 'tests/e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  // Vestavěný PHP server obsluhuje požadavky po jednom.
  workers: 2,
  reporter: [['list']],
  use: {
    baseURL: FULL,
    locale: 'cs-CZ',
    trace: 'retain-on-failure',
  },
  projects: [
    { name: 'msedge', use: { ...devices['Desktop Edge'], channel: 'msedge' } },
    { name: 'webkit', use: { ...devices['Desktop Safari'] } },
    { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
  ],
  webServer: [server(8091, process.env.E2E_PIPELINE ? 'full-pipeline' : 'full'), server(8092, 'minimal')],
});
