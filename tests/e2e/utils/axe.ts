import type { Page } from '@playwright/test';

/**
 * axe-core's serious and critical violations inside our screen's `.wrap`, as "id (impact, n nodes)".
 * axe-core comes with @wordpress/scripts (through eslint-plugin-jsx-a11y): no dependency of our own.
 */
export async function seriousViolations( page: Page ): Promise< string[] > {
	await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	const results = await page.evaluate( () =>
		( window as unknown as { axe: { run: ( context: unknown, options: unknown ) => Promise< { violations: { id: string; impact: string | null; nodes: unknown[] }[] } > } } ).axe.run(
			{ include: [ '#wpbody-content .wrap' ] },
			{ runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice' ] }
		)
	);
	return results.violations
		.filter( ( v ) => v.impact === 'serious' || v.impact === 'critical' )
		.map( ( v ) => `${ v.id } (${ v.impact }, ${ v.nodes.length } nodes)` );
}
