import { getBlockStyles } from '../button-style';

const base = '#block';
const button = '#block .wp-block-button__link';

/**
 * Builds a block style object with the same value in every color the block reads.
 *
 * @param {string} value Color value.
 * @return {Object} Style object.
 */
const styleWith = ( value ) => ( {
	color: { background: value },
	elements: { link: { color: { text: value }, ':hover': { color: { text: value } } } },
} );

describe( 'Follow Me button styles', () => {
	beforeAll( () => {
		document.documentElement.style.setProperty( '--wp--preset--color--vivid-red', '#cf2e2e' );
	} );

	test( 'colors style the button', () => {
		const css = getBlockStyles(
			base,
			{
				color: { background: 'rgb(255, 255, 255)' },
				elements: {
					link: {
						color: { text: '#ff000080' },
						':hover': { color: { text: 'var:preset|color|vivid-red' } },
					},
				},
			},
			''
		);

		expect( css ).toBe(
			`${ button } { background-color: #ff0000; }\n` +
				`${ button } { color: rgb(255, 255, 255); }\n` +
				`${ button }:hover { background-color: var(--wp--preset--color--vivid-red); }\n` +
				`${ button }:focus { background-color: var(--wp--preset--color--vivid-red); }\n`
		);
	} );

	test( 'a color with a slash styles the button', () => {
		expect( getBlockStyles( base, { color: { background: 'rgb(0 0 0 / 50%)' } }, '' ) ).toBe(
			`${ button } { color: rgb(0 0 0 / 50%); }\n`
		);
	} );

	test( 'a preset background color styles the button text', () => {
		expect( getBlockStyles( base, {}, 'vivid-red' ) ).toBe(
			`${ button } { color: var(--wp--preset--color--vivid-red); }\n`
		);
	} );

	test.each( [
		'red} body { display: none } a { color: red',
		'#a}*{x:y',
		'red; background-image: url(https://example.example/a.png)',
		'red /* comment */',
		'red !important',
		'"red"',
	] )( 'a value that is not a color adds no rule: %s', ( value ) => {
		expect( getBlockStyles( base, styleWith( value ), '' ) ).toBe( '' );
	} );

	test( 'a block id that is not an id adds no rule', () => {
		expect( getBlockStyles( '#a, body { display: none } #b', styleWith( '#000' ), '' ) ).toBe( '' );
	} );
} );
