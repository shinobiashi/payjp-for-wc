/* eslint-disable no-console */
/**
 * Browser checks for the compat-check skill.
 *
 * Usage: COMPAT_RUN_DIR=<dir> node check.js [all | admin order resubmit shortcode customer ...]
 * (env.sh check runs it and pipes the output to summarize.py.)
 *
 * Reads <dir>/state.env, written by `env.sh setup`. Prints one JSON line per page visited and
 * writes screenshots and a report per section to <dir>/out/. PAY.JP must be answered by the stub
 * (payjp-api-stub.php): the return URL is opened directly, as PAY.JP would redirect after paying.
 */
'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );

const REPO_ROOT = path.resolve( __dirname, '../../../..' );
const RUN_DIR = process.env.COMPAT_RUN_DIR;
const ALL = [ 'admin', 'order', 'resubmit', 'shortcode', 'customer' ];

if ( ! RUN_DIR ) {
	console.error( 'Set COMPAT_RUN_DIR to the directory env.sh setup used.' );
	process.exit( 2 );
}

function loadPlaywright() {
	for ( const name of [ 'playwright', '@playwright/test' ] ) {
		try {
			return require( require.resolve( name, { paths: [ REPO_ROOT ] } ) );
		} catch {}
	}
	console.error( 'Playwright is not installed in ' + REPO_ROOT + ' (npm ci).' );
	process.exit( 2 );
}

const state = Object.fromEntries(
	fs
		.readFileSync( path.join( RUN_DIR, 'state.env' ), 'utf8' )
		.split( '\n' )
		.map( ( line ) => line.match( /^([A-Z_]+)=(.*)$/ ) )
		.filter( Boolean )
		.map( ( m ) => [ m[ 1 ], m[ 2 ] ] )
);

const BASE = state.BASE_URL;
const PRODUCT_ID = state.PRODUCT_ID;
const GUEST_EMAIL = state.GUEST_EMAIL;
const TASKS = process.env.COMPAT_TASKS;
const ADMIN_USER = process.env.COMPAT_ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.COMPAT_ADMIN_PASS || 'password';
const OUT = path.join( RUN_DIR, 'out' );
fs.mkdirSync( OUT, { recursive: true } );

const requested = process.argv.slice( 2 );
const sections = ! requested.length || requested.includes( 'all' ) ? ALL : requested;
const unknown = sections.filter( ( s ) => ! ALL.includes( s ) );
if ( unknown.length ) {
	console.error( 'Unknown section: ' + unknown.join( ', ' ) + '. Use all or ' + ALL.join( ', ' ) + '.' );
	process.exit( 2 );
}

let report = [];

function origin( url ) {
	if ( ! url ) {
		return 'other';
	}
	if ( /(^|\.)pay\.jp\//.test( url.replace( /^https?:\/\//, '' ) ) ) {
		return 'payjp';
	}
	if ( /\/plugins\/payjp-for-wc\//.test( url ) ) {
		return 'plugin';
	}
	return 'other';
}

async function phpSignals( page ) {
	return page.evaluate( () => {
		const html = document.documentElement.outerHTML;
		// Only shows when WP_DEBUG_DISPLAY is on; env.sh check reads debug.log for the rest.
		return {
			fatal: /There has been a critical error|Fatal error:|Parse error:/.test( html ),
			phpNotice: /<b>(Warning|Notice|Deprecated)<\/b>:/.test( html ),
		};
	} );
}

/**
 * Open a page (or stay on the current one when url is null), run the checks and record
 * console errors and warnings, page errors and HTTP errors seen meanwhile.
 *
 * @param {Object}        page   Playwright page.
 * @param {string}        label  Step label; also the screenshot name.
 * @param {string|null}   url    Path to open, or null.
 * @param {Function|null} checks Async function returning { ...values, expect: { name: bool } }.
 */
async function visit( page, label, url, checks ) {
	const events = [];
	const onConsole = ( msg ) => {
		if ( [ 'error', 'warning' ].includes( msg.type() ) ) {
			const loc = msg.location() || {};
			events.push( { kind: 'console.' + msg.type(), origin: origin( loc.url ), text: msg.text().slice( 0, 300 ), url: loc.url || '' } );
		}
	};
	const onPageError = ( err ) =>
		events.push( { kind: 'pageerror', origin: origin( String( err.stack ) ), text: String( err.message ).slice( 0, 300 ) } );
	const onResponse = ( res ) => {
		if ( res.status() >= 400 ) {
			events.push( { kind: 'http' + res.status(), origin: origin( res.url() ), text: res.request().method() + ' ' + res.url() } );
		}
	};
	page.on( 'console', onConsole );
	page.on( 'pageerror', onPageError );
	page.on( 'response', onResponse );

	let status = null;
	let result = {};
	try {
		if ( url ) {
			const res = await page.goto( BASE + url, { waitUntil: 'load', timeout: 45000 } );
			status = res ? res.status() : null;
			await page.waitForLoadState( 'networkidle', { timeout: 15000 } ).catch( () => {} );
		}
		result = checks ? await checks( page ) : {};
	} catch ( e ) {
		result.error = String( e.message ).split( '\n' )[ 0 ];
	}
	const signals = await phpSignals( page ).catch( () => ( {} ) );
	await page.screenshot( { path: path.join( OUT, label.replace( /[^a-z0-9]+/gi, '_' ) + '.png' ), fullPage: true } ).catch( () => {} );
	page.off( 'console', onConsole );
	page.off( 'pageerror', onPageError );
	page.off( 'response', onResponse );

	const entry = { label, url: page.url().replace( BASE, '' ), status, signals, result, events };
	report.push( entry );
	console.log( JSON.stringify( entry ) );
	return entry;
}

async function login( context, user, pass ) {
	const page = await context.newPage();
	await page.goto( BASE + '/wp-login.php', { waitUntil: 'load' } );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', pass );
	await Promise.all( [ page.waitForNavigation( { waitUntil: 'load' } ), page.click( '#wp-submit' ) ] );
	return page;
}

/**
 * Stop the section when a step the next ones build on did not get through.
 *
 * @param {Object} entry Entry returned by visit().
 * @return {Object} The entry.
 */
function must( entry ) {
	if ( entry.result.error ) {
		throw new Error( 'stopped after ' + entry.label + ': ' + entry.result.error );
	}
	return entry;
}

const cartCount = ( p ) =>
	p.evaluate( async () => {
		const r = await fetch( '/wp-json/wc/store/v1/cart', { credentials: 'same-origin' } );
		return ( await r.json() ).items_count;
	} );

/**
 * What the plugin stored on an order the check created, read with wp-tasks.php in the CLI container.
 *
 * @param {string} id Order ID.
 * @return {Object} { status, payment_method, paid, transaction_id, payjp_meta }.
 */
function orderRecord( id ) {
	if ( ! TASKS || ! state.CLI_CONTAINER ) {
		throw new Error( 'run check.js through env.sh check: it needs COMPAT_TASKS and state.env' );
	}
	const out = execFileSync( 'docker', [ 'exec', state.CLI_CONTAINER, 'wp', 'eval-file', TASKS, 'order', String( id ), GUEST_EMAIL ], { encoding: 'utf8' } );
	return JSON.parse( out.trim().split( '\n' ).pop() );
}

// A card order the stub paid: payment_complete() ran and recorded the flow as the transaction.
const paidByCard = ( o ) =>
	'payjp_card' === o.payment_method && o.paid && [ 'processing', 'completed' ].includes( o.status ) && /^pfw_compatcheck_/.test( o.transaction_id );

const orderFromUrl = ( u ) => {
	const m = u.match( /order-(?:pay|received)\/(\d+)\/?.*[?&]key=([^&]+)/ );
	return m ? { id: m[ 1 ], key: decodeURIComponent( m[ 2 ] ) } : null;
};

async function fillIfEmpty( loc, value ) {
	if ( ( await loc.count() ) && ( await loc.first().isVisible() ) && '' === ( await loc.first().inputValue().catch( () => 'x' ) ) ) {
		await loc.first().fill( value );
	}
}

/**
 * Fill the block checkout by field ID (the labels follow the site language), pick a
 * payment method and place the order. Waits for the network to settle after picking
 * the method: clicking during WooCommerce's own update gets a 409 from the session guard.
 *
 * @param {Object} p      Playwright page on the checkout block.
 * @param {string} method Payment method ID.
 */
async function placeBlockOrder( p, method ) {
	await p.waitForSelector( '.wc-block-checkout', { timeout: 30000 } );
	await fillIfEmpty( p.locator( '#email' ), GUEST_EMAIL );
	for ( const type of [ 'shipping', 'billing' ] ) {
		await fillIfEmpty( p.locator( `#${ type }-last_name` ), 'Check' );
		await fillIfEmpty( p.locator( `#${ type }-first_name` ), 'Compat' );
		await fillIfEmpty( p.locator( `#${ type }-postcode` ), '100-0001' );
		const st = p.locator( `#${ type }-state` );
		if ( ( await st.count() ) && ( await st.first().isVisible() ) ) {
			if ( 'select' === ( await st.first().evaluate( ( e ) => e.tagName.toLowerCase() ) ) ) {
				if ( '' === ( await st.first().inputValue() ) ) {
					await st.first().selectOption( 'JP13' );
				}
			} else {
				await fillIfEmpty( st, 'Tokyo' );
			}
		}
		await fillIfEmpty( p.locator( `#${ type }-city` ), 'Chiyoda-ku' );
		await fillIfEmpty( p.locator( `#${ type }-address_1` ), '1-1 Chiyoda' );
		await fillIfEmpty( p.locator( `#${ type }-phone` ), '0312345678' );
	}
	await p.locator( `input[name="radio-control-wc-payment-method-options"][value="${ method }"]` ).check( { force: true } );
	await p.waitForTimeout( 1000 );
	await p.waitForLoadState( 'networkidle', { timeout: 15000 } ).catch( () => {} );
	await p.waitForTimeout( 1500 );
	await p.locator( '.wc-block-components-checkout-place-order-button' ).click();
}

async function placeClassicOrder( p, method ) {
	await p.waitForSelector( 'form.checkout', { timeout: 30000 } );
	const set = ( sel, val ) => fillIfEmpty( p.locator( sel ), val );
	await set( '#billing_last_name', 'Check' );
	await set( '#billing_first_name', 'Compat' );
	await set( '#billing_postcode', '100-0001' );
	if ( await p.locator( 'select#billing_state' ).count() ) {
		await p.locator( 'select#billing_state' ).selectOption( 'JP13', { force: true } );
	}
	await set( '#billing_city', 'Chiyoda-ku' );
	await set( '#billing_address_1', '1-1 Chiyoda' );
	await set( '#billing_phone', '0312345678' );
	await set( '#billing_email', GUEST_EMAIL );
	await p.waitForSelector( '.blockUI', { state: 'detached', timeout: 15000 } ).catch( () => {} );
	await p.locator( `#payment_method_${ method }` ).check( { force: true } );
	await p.waitForTimeout( 1500 );
	await p.waitForSelector( '.blockUI', { state: 'detached', timeout: 15000 } ).catch( () => {} );
	await p.locator( '#place_order' ).click();
}

/**
 * On the order-pay page: record what the plugin rendered, then open the return URL
 * PAY.JP would redirect to and check the order was received and the cart emptied.
 *
 * @param {Object} page  Playwright page on order-pay.
 * @param {string} label Step label prefix.
 * @return {Object} The order { id, key }.
 */
async function payAndReturn( page, label ) {
	const order = orderFromUrl( page.url() );
	if ( ! order ) {
		throw new Error( 'stopped: ' + page.url() + ' is not an order-pay URL' );
	}
	await visit( page, label + '-order-pay', null, async ( p ) => {
		await p.waitForTimeout( 3000 );
		const receiptForm = await p.locator( '#payjp-card-receipt-form' ).count();
		const paymentsJs = await p.evaluate( () => !! document.querySelector( 'script[src*="js.pay.jp/payments.js"]' ) );
		return {
			order,
			pluginScripts: await p.evaluate( () =>
				Array.from( document.querySelectorAll( 'script[src*="payjp-for-wc"]' ) ).map( ( s ) => s.src.replace( /^.*plugins\//, '' ) )
			),
			payButton: await p.locator( '#payjp-card-pay-button' ).count(),
			alertRegions: await p.locator( '[role="alert"][aria-live="polite"]' ).count(),
			expect: { receiptForm: receiptForm > 0, paymentsJsLoaded: paymentsJs },
		};
	} );
	// The thank-you page and the empty cart come whether or not the payment was recorded
	// (pending flows and WC's own cart clearing get there too), so the order itself is read.
	await visit( page, label + '-return', `/?payjp-return=1&order_id=${ order.id }&key=${ encodeURIComponent( order.key ) }`, async ( p ) => {
		const received = /order-received/.test( p.url() );
		const cartAfter = await cartCount( p );
		const recorded = orderRecord( order.id );
		return {
			heading: ( await p.locator( 'h1, .wc-block-order-confirmation-status' ).first().textContent().catch( () => '' ) ).trim().slice( 0, 80 ),
			cartAfter,
			recorded,
			expect: { received, cartEmptied: 0 === cartAfter, paymentRecorded: paidByCard( recorded ) },
		};
	} );
	return order;
}

const SECTIONS = {
	async admin( browser ) {
		const ctx = await browser.newContext();
		const page = await login( ctx, ADMIN_USER, ADMIN_PASS );
		await visit( page, 'admin-dashboard', '/wp-admin/', async ( p ) => ( {
			footer: ( await p.locator( '#footer-upgrade' ).textContent().catch( () => '' ) ).trim(),
			expect: { loggedIn: /\/wp-admin\//.test( p.url() ) },
		} ) );
		await visit( page, 'admin-plugins', '/wp-admin/plugins.php', async ( p ) => ( {
			expect: { pluginActive: 1 === ( await p.locator( 'tr[data-slug="payjp-for-wc"].active' ).count() ) },
		} ) );
		await visit( page, 'admin-payjp-tab', '/wp-admin/admin.php?page=wc-settings&tab=payjp', async ( p ) => {
			const inputs = await p.locator( 'input[name*="payjp"], input[id*="payjp"]' ).count();
			return { inputs, expect: { settingsShown: inputs > 0 } };
		} );
		for ( const id of [ 'payjp_card', 'payjp_paypay' ] ) {
			await visit( page, `admin-section-${ id }`, `/wp-admin/admin.php?page=wc-settings&tab=checkout&section=${ id }`, async ( p ) => {
				const inputs = await p.locator( `input[name^="woocommerce_${ id }_"], select[name^="woocommerce_${ id }_"]` ).count();
				return { inputs, expect: { settingsShown: inputs > 0 } };
			} );
		}
		await visit( page, 'admin-payments-list', '/wp-admin/admin.php?page=wc-settings&tab=checkout', async ( p ) => {
			await p.waitForTimeout( 3000 );
			// The gateway rows carry the gateway ID (WC 11.x settings). The text "PAY.JP" alone is
			// also the plugin's own settings tab, which shows whatever the gateways do.
			const rows = await p.locator( '#payjp_card, #payjp_paypay' ).evaluateAll( ( els ) => els.map( ( e ) => e.id ) );
			return { rows, expect: { cardListed: rows.includes( 'payjp_card' ), paypayListed: rows.includes( 'payjp_paypay' ) } };
		} );
		await visit( page, 'admin-orders-list', '/wp-admin/admin.php?page=wc-orders', async ( p ) => ( {
			rows: await p.locator( '#the-list tr' ).count(),
		} ) );
		if ( state.ADMIN_ORDER_ID ) {
			await visit( page, 'admin-order-edit', `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ state.ADMIN_ORDER_ID }`, async ( p ) => ( {
				order: state.ADMIN_ORDER_ID,
				payment: ( await p.locator( '.woocommerce-order-data__meta' ).first().textContent().catch( () => '' ) ).replace( /\s+/g, ' ' ).trim().slice( 0, 160 ),
				// do-api-refund appears only when the order's gateway can refund it (WC asks the gateway).
				expect: { gatewayRefund: ( await p.locator( 'button.do-api-refund' ).count() ) > 0 },
			} ) );
		}
		await ctx.close();
	},

	async order( browser ) {
		const ctx = await browser.newContext();
		const page = await ctx.newPage();
		await visit( page, 'order-add-to-cart', '/?add-to-cart=' + PRODUCT_ID );
		must( await visit( page, 'order-block-checkout', '/checkout/', async ( p ) => {
			await p.waitForSelector( '.wc-block-checkout', { timeout: 30000 } );
			await p.waitForTimeout( 2000 );
			const methods = await p
				.locator( 'input[name="radio-control-wc-payment-method-options"]' )
				.evaluateAll( ( els ) => els.map( ( e ) => e.value ) );
			await placeBlockOrder( p, 'payjp_card' );
			await p.waitForURL( /order-pay/, { timeout: 30000 } );
			return {
				methods,
				cartAtOrderPay: await cartCount( p ),
				expect: { cardOffered: methods.includes( 'payjp_card' ), paypayOffered: methods.includes( 'payjp_paypay' ), reachedOrderPay: true },
			};
		} ) );
		const order = await payAndReturn( page, 'order' );
		fs.writeFileSync( path.join( OUT, 'order.json' ), JSON.stringify( order ) );
		await ctx.close();
	},

	async resubmit( browser ) {
		const ctx = await browser.newContext();
		const page = await ctx.newPage();
		const ids = {};
		await visit( page, 'resubmit-add-to-cart', '/?add-to-cart=' + PRODUCT_ID );
		must( await visit( page, 'resubmit-1-card', '/checkout/', async ( p ) => {
			await placeBlockOrder( p, 'payjp_card' );
			await p.waitForURL( /order-pay/, { timeout: 30000 } );
			ids.first = orderFromUrl( p.url() );
			return { order: ids.first, expect: { reachedOrderPay: !! ids.first } };
		} ) );
		must( await visit( page, 'resubmit-2-card-again', '/checkout/', async ( p ) => {
			await placeBlockOrder( p, 'payjp_card' );
			await p.waitForURL( /order-pay/, { timeout: 30000 } );
			ids.second = orderFromUrl( p.url() );
			return { order: ids.second, expect: { sameOrder: !! ids.second && ids.second.id === ids.first?.id } };
		} ) );
		await visit( page, 'resubmit-3-cod', '/checkout/', async ( p ) => {
			await placeBlockOrder( p, 'cod' );
			await p.waitForURL( /order-received/, { timeout: 30000 } );
			ids.third = orderFromUrl( p.url() );
			const cartAfter = await cartCount( p );
			const recorded = ids.third ? orderRecord( ids.third.id ) : {};
			// The switch away from PAY.JP clears the flow and the transaction (_payjp_flow_livemode stays; known, harmless).
			const flowCleared = 'cod' === recorded.payment_method && '' === recorded.transaction_id && ! ( recorded.payjp_meta || [] ).includes( '_payjp_payment_flow_id' );
			return {
				order: ids.third,
				cartAfter,
				recorded,
				expect: { sameOrder: !! ids.third && ids.third.id === ids.first?.id, cartEmptied: 0 === cartAfter, flowCleared },
			};
		} );
		fs.writeFileSync( path.join( OUT, 'resubmit.json' ), JSON.stringify( ids ) );
		await ctx.close();
	},

	async shortcode( browser ) {
		const ctx = await browser.newContext();
		const page = await ctx.newPage();
		await visit( page, 'shortcode-add-to-cart', '/?add-to-cart=' + PRODUCT_ID );
		must( await visit( page, 'shortcode-checkout', `/${ state.PAGE_SLUG }/`, async ( p ) => {
			await p.waitForSelector( 'form.checkout', { timeout: 30000 } );
			await p.waitForTimeout( 2000 );
			const methods = await p.locator( 'input[name="payment_method"]' ).evaluateAll( ( els ) => els.map( ( e ) => e.value ) );
			await placeClassicOrder( p, 'payjp_card' );
			await p.waitForURL( /order-pay/, { timeout: 30000 } );
			return {
				methods,
				expect: { cardOffered: methods.includes( 'payjp_card' ), paypayOffered: methods.includes( 'payjp_paypay' ), reachedOrderPay: true },
			};
		} ) );
		const order = await payAndReturn( page, 'shortcode' );
		fs.writeFileSync( path.join( OUT, 'shortcode.json' ), JSON.stringify( order ) );
		await ctx.close();
	},

	async customer( browser ) {
		if ( ! state.CUSTOMER_PASS ) {
			throw new Error( 'state.env has no CUSTOMER_PASS. Run env.sh setup.' );
		}
		const ctx = await browser.newContext();
		const page = await login( ctx, state.CUSTOMER_LOGIN, state.CUSTOMER_PASS );
		await visit( page, 'customer-my-account', '/my-account/', async ( p ) => ( {
			expect: { loggedIn: ( await p.locator( '.woocommerce-MyAccount-navigation' ).count() ) > 0 },
		} ) );
		await visit( page, 'customer-payment-methods', '/my-account/payment-methods/' );
		const setupResponses = [];
		page.on( 'response', async ( res ) => {
			if ( /\/payjp\/v2\/setup-flow/.test( res.url() ) ) {
				setupResponses.push( { status: res.status(), body: ( await res.text().catch( () => '' ) ).slice( 0, 160 ) } );
			}
		} );
		await visit( page, 'customer-add-payment-method', '/my-account/add-payment-method/', async ( p ) => {
			await p.waitForTimeout( 4000 );
			const mountPoints = await p.evaluate( () =>
				Array.from( document.querySelectorAll( '[id*="payjp"]' ) ).map( ( e ) => e.tagName.toLowerCase() + '#' + e.id ).slice( 0, 10 )
			);
			return {
				setupResponses,
				mountPoints,
				// #payjp-setup-form is the plugin's own; WC's radio input#payment_method_payjp_card is there anyway.
				expect: { setupFlowOk: setupResponses.some( ( r ) => 200 === r.status ), setupFormShown: mountPoints.includes( 'div#payjp-setup-form' ) },
			};
		} );
		await ctx.close();
	},
};

( async () => {
	const { chromium } = loadPlaywright();
	// localhost can resolve to ::1 and reach another process on the same port.
	const browser = await chromium.launch( { args: [ '--host-resolver-rules=MAP localhost 127.0.0.1' ] } );
	let failed = false;
	for ( const name of sections ) {
		report = [];
		try {
			await SECTIONS[ name ]( browser );
		} catch ( e ) {
			failed = true;
			console.log( JSON.stringify( { label: name + '-aborted', url: '', status: null, signals: {}, result: { error: String( e.message ).split( '\n' )[ 0 ] }, events: [] } ) );
		}
		fs.writeFileSync( path.join( OUT, 'report-' + name + '.json' ), JSON.stringify( report, null, 2 ) );
	}
	await browser.close();
	process.exit( failed ? 1 : 0 );
} )().catch( ( e ) => {
	console.error( e );
	process.exit( 1 );
} );
