import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test, expect } from '@playwright/test';

// Visual regression of the printed documents (SPEC §9, decision 3b, Must never 3): the fixture PDFs, each page
// rendered to a PNG at 100 dpi and compared with the reference in visual.spec.ts-snapshots/. A change to how a
// document looks fails here until the references are updated on purpose, with
// `npx playwright test tests/e2e/visual.spec.ts --update-snapshots`, in a PR that says why and shows before and after.

const PLUGIN = 'wp-content/plugins/performant-pdf-invoices';

// Small enough to catch a moved column or a changed font, large enough for anti-aliasing between poppler builds (#40).
const TOLERANCE = { maxDiffPixelRatio: 0.001, threshold: 0.1 };

// WP-CLI on the site under test: directly when the tests run in the site's container (bin/check), else wp-env.
function wp( ...args: string[] ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'wp', args, { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
}

// A folder both this process and WP-CLI can write and read: a temporary one in the site's container; in wp-env, one in
// the plugin's artifacts/ folder, which wp-env shares with its container.
function outputFolder(): { local: string; forWp: string } {
	if ( process.env.PERFPDF_WP_ROOT ) {
		const local = fs.mkdtempSync( path.join( os.tmpdir(), 'perfpdf-visual-' ) );
		return { local, forWp: local };
	}
	const local = path.join( process.cwd(), 'artifacts', 'visual-pdfs' );
	fs.rmSync( local, { recursive: true, force: true } );
	return { local, forWp: 'artifacts/visual-pdfs' };
}

// Every page of a PDF as PNGs, in page order. Fails, never skips, without pdftoppm: this test guards Must never 3.
function pages( pdf: string ): Buffer[] {
	const prefix = pdf.replace( /\.pdf$/, '' );
	try {
		execFileSync( 'pdftoppm', [ '-png', '-r', '100', pdf, prefix ], { stdio: [ 'ignore', 'ignore', 'pipe' ] } );
	} catch ( error ) {
		const missing = ( error as NodeJS.ErrnoException ).code === 'ENOENT';
		throw new Error( missing ? 'pdftoppm is missing: install poppler-utils (the visual-regression test needs it).' : String( error ) );
	}
	const base = path.basename( prefix );
	return fs
		.readdirSync( path.dirname( pdf ) )
		.filter( ( file ) => file.startsWith( `${ base }-` ) && file.endsWith( '.png' ) )
		.sort() // pdftoppm pads the page numbers, so this is page order.
		.map( ( file ) => fs.readFileSync( path.join( path.dirname( pdf ), file ) ) );
}

test.describe( 'Printed documents look the same', () => {
	let folder = '';

	test.beforeAll( () => {
		wp( 'plugin', 'activate', 'performant-pdf-invoices' );
		const out = outputFolder();
		folder = out.local;
		wp( 'eval-file', `${ PLUGIN }/tests/fixtures/render-documents.php`, out.forWp );
	} );

	test.afterAll( () => {
		if ( process.env.PERFPDF_WP_ROOT && folder ) {
			fs.rmSync( folder, { recursive: true, force: true } );
		}
	} );

	for ( const name of [ 'invoice-a4', 'invoice-letter', 'packing-slip-a4', 'invoice-10-lines', 'invoice-tax-summary' ] ) {
		test( `${ name }: one page, as the reference`, () => {
			const images = pages( path.join( folder, `${ name }.pdf` ) );
			expect( images ).toHaveLength( 1 );
			expect( images[ 0 ] ).toMatchSnapshot( `${ name }.png`, TOLERANCE );
		} );
	}

	test( 'invoice-200-lines: the first and last page, as the references', () => {
		const images = pages( path.join( folder, 'invoice-200-lines.pdf' ) );
		expect( images.length ).toBeGreaterThan( 1 );
		expect( images[ 0 ] ).toMatchSnapshot( 'invoice-200-lines-first.png', TOLERANCE );
		expect( images[ images.length - 1 ] ).toMatchSnapshot( 'invoice-200-lines-last.png', TOLERANCE );
	} );
} );
