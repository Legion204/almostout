import { defineConfig } from '@playwright/test';
import { ARTIFACTS, BASE } from './helpers/sandbox';

/**
 * AlmostOut browser tests. They run ONLY against the isolated sandbox
 * (bin/sandbox.sh: a copy of the dev database served on 127.0.0.1:8890).
 */
export default defineConfig({
	testDir: './specs',
	outputDir: `${ ARTIFACTS }/test-results`,
	globalSetup: './helpers/global-setup.ts',
	fullyParallel: false,
	workers: 1, // The scenarios share one store and run background jobs: keep them in order.
	timeout: 120_000,
	expect: { timeout: 15_000 },
	retries: 0,
	reporter: [
		[ 'list' ],
		[ 'html', { outputFolder: `${ ARTIFACTS }/html-report`, open: 'never' } ],
		[ 'json', { outputFile: `${ ARTIFACTS }/results.json` } ],
	],
	use: {
		baseURL: BASE,
		channel: 'chrome', // The system Google Chrome: no browser download needed.
		headless: true,
		viewport: { width: 1400, height: 1000 },
		screenshot: 'only-on-failure',
		trace: 'retain-on-failure',
		video: 'retain-on-failure',
		actionTimeout: 20_000,
		navigationTimeout: 45_000,
	},
});
