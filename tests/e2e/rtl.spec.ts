import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test, expect } from '@playwright/test';

// Right-to-left documents (#29; SPEC §9 "RTL order renders right-to-left", F6, decision 3b). The Hebrew and Arabic
// fixtures carry the store locale (he_IL, ar) and `rtl`, as DocumentData builds them; each is printed, its first page
// rendered at 100 dpi and compared with the reference in rtl.spec.ts-snapshots/, and the first line of the parties
// block ("Bill to") must end at the right margin. The CJK fixture's page is kept as a reference too (fallback font).

const PLUGIN = 'wp-content/plugins/performant-pdf-invoices';
const TOLERANCE = { maxDiffPixelRatio: 0.001, threshold: 0.1 };

// A4 is 595 pt wide and the templates' side margins are 16 mm (45.4 pt): the text area ends at about 549.9 pt.
const RIGHT_EDGE = 595.28 - 45.35;

function wp( ...args: string[] ): string {
	if ( process.env.PERFPDF_WP_ROOT ) {
		return execFileSync( 'wp', args, { cwd: process.env.PERFPDF_WP_ROOT, encoding: 'utf8' } );
	}
	return execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'wp', ...args ], { encoding: 'utf8' } );
}

function outputFolder(): { local: string; forWp: string } {
	if ( process.env.PERFPDF_WP_ROOT ) {
		const local = fs.mkdtempSync( path.join( os.tmpdir(), 'perfpdf-rtl-' ) );
		return { local, forWp: local };
	}
	const local = path.join( process.cwd(), 'artifacts', 'rtl-pdfs' );
	fs.rmSync( local, { recursive: true, force: true } );
	return { local, forWp: 'artifacts/rtl-pdfs' };
}

function firstPage( pdf: string ): Buffer {
	const prefix = pdf.replace( /\.pdf$/, '' );
	execFileSync( 'pdftoppm', [ '-png', '-r', '100', '-f', '1', '-l', '1', '-singlefile', pdf, prefix ] );
	return fs.readFileSync( `${ prefix }.png` );
}

// The right edge, in points, of the first text line that starts with the given words.
function lineRight( pdf: string, starts: string ): number {
	const xml = execFileSync( 'pdftotext', [ '-bbox-layout', '-f', '1', '-l', '1', '-enc', 'UTF-8', pdf, '-' ], { encoding: 'utf8' } );
	for ( const line of xml.matchAll( /<line xMin="[\d.]+" yMin="[\d.]+" xMax="([\d.]+)" yMax="[\d.]+">([\s\S]*?)<\/line>/g ) ) {
		const text = line[ 2 ].replace( /<[^>]+>/g, ' ' ).replace( /\s+/g, ' ' ).trim();
		if ( text.startsWith( starts ) ) {
			return parseFloat( line[ 1 ] );
		}
	}
	throw new Error( `No line starting "${ starts }" in ${ path.basename( pdf ) }` );
}

test.describe( 'Right-to-left and CJK documents', () => {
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

	for ( const name of [ 'invoice-hebrew', 'invoice-arabic' ] ) {
		test( `${ name }: the parties block starts at the right margin, as the reference`, () => {
			const pdf = path.join( folder, `${ name }.pdf` );
			expect( lineRight( pdf, 'BILL TO' ) ).toBeGreaterThan( RIGHT_EDGE - 6 );
			expect( firstPage( pdf ) ).toMatchSnapshot( `${ name }.png`, TOLERANCE );
		} );
	}

	test( 'invoice-cjk-fonts: as the reference', () => {
		expect( firstPage( path.join( folder, 'invoice-cjk-fonts.pdf' ) ) ).toMatchSnapshot( 'invoice-cjk-fonts.png', TOLERANCE );
	} );
} );
