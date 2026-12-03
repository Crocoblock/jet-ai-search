const { test, before, after } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { chromium } = require( 'playwright-core' );

const url = new URL( process.env.JET_AI_SEARCH_TEST_BROWSER_URL );
assert.equal( url.hostname, '127.0.0.1', 'Use a disposable loopback WordPress install.' );

let browser;
let context;

/** Start a clean Chromium context and authenticate on the disposable installation. */
before( async () => {
	browser = await chromium.launch( { executablePath: process.env.JET_AI_SEARCH_TEST_CHROMIUM } );
	context = await browser.newContext();
	const page = await context.newPage();
	try {
		await page.goto( new URL( '/wp-login.php', url ).href );
		await page.locator( '#user_login' ).fill( process.env.JET_AI_SEARCH_TEST_BROWSER_USER );
		await page.locator( '#user_pass' ).fill( process.env.JET_AI_SEARCH_TEST_BROWSER_PASSWORD );
		await page.locator( '#wp-submit' ).click();
		await page.waitForURL( '**/wp-admin/**' );
	} finally {
		await page.close();
	}
} );

/** Close the fixture browser and discard its login state. */
after( async () => {
	await browser?.close();
} );

/**
 * Open the real admin page in a new tab and wait for the core app to render.
 *
 * @return {Promise<import('playwright-core').Page>} Mounted admin page.
 */
async function settingsPage() {
	const page = await context.newPage();
	await page.goto( new URL( '/wp-admin/options-general.php?page=jet-ai-search', url ).href );
	await page.getByRole( 'heading', { name: 'Fetched Content Statistics', exact: true } ).waitFor();
	return page;
}

/**
 * Submit the shared settings form and wait for its AJAX response.
 *
 * @param {import('playwright-core').Page} page Admin page.
 * @return {Promise<Object>} Submitted settings after the server accepts them.
 */
async function save( page ) {
	const response = page.waitForResponse( ( response ) => {
		return response.url().includes( 'action=jet_ai_search_dispatch' )
			&& response.request().postDataJSON()?.dispatch === 'settings.dispatch_update';
	} );
	await page.getByRole( 'button', { name: 'Update Settings', exact: true } ).first().click();
	const saved = await response;
	assert.equal( ( await saved.json() ).success, true );
	return saved.request().postDataJSON().settings;
}

if ( process.env.JET_AI_SEARCH_TEST_BROWSER_INACTIVE === '1' ) {
	test( 'ACT-1: settings page opens without the WooCommerce section', async () => {
		const page = await settingsPage();
		try {
			assert.equal( await page.getByRole( 'heading', { name: 'WooCommerce', exact: true } ).count(), 0 );
			assert.equal( await page.getByLabel( 'Out-of-stock handling', { exact: true } ).count(), 0 );
			await save( page );
		} finally {
			await page.close();
		}
	} );
} else {
	test( 'UI-1: WooCommerce provides just the three stock choices below core sections', async () => {
		const page = await settingsPage();
		try {
			const headings = await page.locator( '#jet_ai_search_app h3' ).allTextContents();
			const woo = headings.indexOf( 'WooCommerce' );
			assert.ok( woo > headings.indexOf( 'Fetch Content' ) && woo !== -1, headings.join( ', ' ) );
			const control = page.getByLabel( 'Out-of-stock handling', { exact: true } );
			assert.deepEqual( await control.locator( 'option' ).allTextContents(), [ 'Default', 'Hide', 'Show at end' ] );
			assert.equal( await page.getByRole( 'heading', { name: 'WooCommerce', exact: true } )
				.locator( 'xpath=../..' ).locator( 'input, select, textarea' ).count(), 1 );
		} finally {
			await page.close();
		}
	} );

	test( 'UI-2: all policies survive the shared Save action and reloads', async () => {
		const page = await settingsPage();
		try {
			const control = page.getByLabel( 'Out-of-stock handling', { exact: true } );
			assert.equal( await control.count(), 1, 'The stock control should be available.' );
			assert.equal( await control.inputValue(), 'default' );
			for ( const policy of [ 'hide', 'show_at_end', 'default' ] ) {
				await page.getByLabel( 'Results Limit', { exact: true } ).fill( '17' );
				await control.selectOption( policy );
				const submitted = await save( page );
				await page.reload();
				assert.equal( await control.inputValue(), policy );
				const saved = await page.evaluate( () => window.JetAISearchData.settings );
				for ( const key of [ 'api_key', 'embedding_dimension', 'mode', 'strictness', 'limit', 'auto_fetch' ] ) {
					assert.deepEqual( saved[ key ], submitted[ key ], key );
				}
			}
		} finally {
			await page.close();
		}
	} );

	test( 'EXT-1: an independently registered section saves and reloads', async () => {
		const page = await settingsPage();
		try {
			assert.equal( await page.getByRole( 'heading', { name: 'Fixture integration', exact: true } ).count(), 1 );
			const control = page.getByLabel( 'Fixture choice', { exact: true } );
			assert.equal( await control.inputValue(), 'first' );
			await control.selectOption( 'second' );
			await save( page );
			await page.reload();
			assert.equal( await control.inputValue(), 'second' );
		} finally {
			await page.close();
		}
	} );
}
