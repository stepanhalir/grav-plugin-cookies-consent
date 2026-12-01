/**
 * Stejné testy jako playwright.config.ts, ale port 8091 běží s produkčním spojováním
 * a minifikací CSS/JS (prostředí tests/e2e/env/full-pipeline).
 */
process.env.E2E_PIPELINE = '1';

// eslint-disable-next-line @typescript-eslint/no-require-imports
module.exports = require('./playwright.config').default;
