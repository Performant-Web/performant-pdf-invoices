import { execFileSync } from 'node:child_process';

/**
 * A PDF's text through poppler's `pdftotext -layout`, as Tests\PdfText does in PHPUnit, from the bytes a test downloaded.
 *
 * Fails, never skips, without pdftotext: the org pain suite is the guard for P1–P3 (SPEC §3, §9), not an optional extra.
 *
 * @param pdf The PDF's bytes.
 */
export function pdfText( pdf: Buffer ): string {
	try {
		return execFileSync( 'pdftotext', [ '-layout', '-enc', 'UTF-8', '-', '-' ], { input: pdf, encoding: 'utf8', stdio: [ 'pipe', 'pipe', 'pipe' ] } );
	} catch ( error ) {
		if ( ( error as NodeJS.ErrnoException ).code === 'ENOENT' ) {
			throw new Error( 'pdftotext is missing: install poppler-utils (the org pain suite needs it).' );
		}
		throw new Error( `pdftotext failed: ${ String( ( error as { stderr?: string } ).stderr ?? error ) }` );
	}
}
